<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ArtifactAppIcon;
use App\Service\ArtifactDataService;
use App\Service\ArtifactPageImage;
use App\Service\ArtifactIntakeSchema;
use App\Service\ArtifactSsr;
use App\Service\ArtifactPageShell;
use App\Service\ArtifactService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/public/artifacts')]
final class PublicArtifactController extends AbstractController
{
    /** Sélection de l'accueil : collection lisible sans compte de cet artefact public (réglée dans /admin/vitrine). */
    private const SHOWCASE_SLUG = 'accueil-vitrine';
    private const SHOWCASE_COLLECTION = 'vitrine';
    /** Pages de l'app rendues par le serveur (même liste que `renderApp` du viewer). */
    private const APP_PATH = '#^/(?:|admin(?:/[A-Za-z0-9._~/-]*)?|cloud(?:/[A-Za-z0-9._~/-]*)?|demarrer/?)$#';
    /** Cookie indicateur de connexion posé par le viewer : adresse du compte ou `1`, jamais de jeton. */
    private const ACCOUNT_COOKIE = 'artifacts_account';
    private const ACCOUNT_HINT = '/^[^\s<>"\'\\\\\x00-\x1f]{1,254}$/';
    /** Lecture jointe à la page d'artefact : au-delà, le viewer la demande à l'API. */
    private const INLINE_MAX = 2_000_000;

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly ArtifactDataService $artifactData,
        private readonly ArtifactPageImage $pageImage,
        #[Autowire(service: 'limiter.artifacts_public')]
        private readonly RateLimiterFactoryInterface $artifactsPublicLimiter,
        #[Autowire(service: 'limiter.artifacts_intake')]
        private readonly RateLimiterFactoryInterface $artifactsIntakeLimiter,
        /** dist/ du viewer servi par le site Artefacts (même montage que le rendu) : son index.html. */
        #[Autowire('%env(default::RENDER_VIEWER_DIST)%')]
        private readonly ?string $viewerDist = null,
        private readonly ?ArtifactSsr $ssr = null,
    ) {
    }

    #[Route('/{slug}/collections/{name}', name: 'api_public_artifact_collection', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[a-z][a-z0-9_]{0,63}'])]
    public function collection(string $slug, string $name, Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $readKey = $request->query->getString('rk') ?: null;
        $response = $this->json(['member' => $this->artifactData->readPublic(
            $slug,
            $name,
            $request->query->getString('k') ?: null,
            $readKey,
            $user instanceof User ? $user : null,
            $request->query->getString('sort') ?: null,
            $request->query->has('limit') ? max(1, $request->query->getInt('limit')) : null,
        )]);
        // Lecture par lien secret ou membre : jamais en cache partagé.
        $response->headers->set('Cache-Control', $readKey !== null || $user instanceof User ? 'private, no-store' : 'public, max-age=30');

        return $response;
    }

    /**
     * Abonnement en direct à une collection : {mercure: {hubUrl, token, topic, expiresIn} | null}.
     * Les records créés, modifiés ou retirés arrivent ensuite par le hub, sans relire la collection.
     */
    #[Route('/{slug}/collections/{name}/live', name: 'api_public_artifact_collection_live', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[a-z][a-z0-9_]{0,63}'])]
    public function collectionLive(string $slug, string $name, Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $response = $this->json($this->artifactData->livePublic(
            $slug,
            $name,
            $request->query->getString('k') ?: null,
            $request->query->getString('rk') ?: null,
            $user instanceof User ? $user : null,
        ));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Envoi anonyme dans une collecte contrôlée (schéma + session ouverte + quota).
     * Corps : {"data": {...}, "code": "1234"?}
     */
    #[Route('/{slug}/collections/{name}/records', name: 'api_public_artifact_intake', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[a-z][a-z0-9_]{0,63}'])]
    public function intake(string $slug, string $name, Request $request): JsonResponse
    {
        $limit = $this->artifactsIntakeLimiter->create($request->getClientIp() ?: 'anon')->consume(1);
        if (!$limit->isAccepted()) {
            $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            throw new TooManyRequestsHttpException($retry, 'Trop d’envois, réessayez dans quelques secondes.');
        }
        // Un champ `text` (long) peut dépasser le format court : la limite exacte vient ensuite du schéma.
        if (\strlen($request->getContent()) > 4096 + 4 * ArtifactIntakeSchema::MAX_TEXT) {
            return $this->json(['error' => 'Envoi trop volumineux.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        /** @var mixed $body */
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body)) {
            return $this->json(['error' => 'JSON attendu.'], Response::HTTP_BAD_REQUEST);
        }
        $code = $body['code'] ?? null;
        $result = $this->artifactData->createIntakeRecord(
            $slug,
            $name,
            $request->query->getString('k') ?: null,
            $body['data'] ?? null,
            \is_string($code) || \is_int($code) ? (string) $code : null,
            $request->getClientIp() ?: 'anon',
            ($user = $this->getUser()) instanceof User ? $user : null,
        );
        $response = $this->json($result, Response::HTTP_CREATED);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Cartes d'artefacts publics (vitrine, galerie) : `?slugs=a,b,c` (48 au plus) → titre, description et
     * catégories (étiquettes) de chacun, dans l'ordre demandé ; les autres sont omis. `_` ne peut pas
     * commencer un slug : pas de collision avec `/{slug}`.
     */
    #[Route('/_cards', name: 'api_public_artifact_cards', methods: ['GET'])]
    public function cards(Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $slugs = array_values(array_filter(array_map('trim', explode(',', $request->query->getString('slugs'))), static fn (string $s) => $s !== ''));
        $response = $this->json(['cards' => $this->artifacts->publicCards($slugs)]);
        $response->headers->set('Cache-Control', 'public, max-age=60');

        return $response;
    }

    #[Route('/{slug}', name: 'api_public_artifact_get', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function get(string $slug, Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $result = $this->artifacts->publicRead(
            $slug,
            $request->query->getString('k') ?: null,
            $user instanceof User ? $user : null,
            $request->query->getBoolean('draft'),
            $request->getSchemeAndHttpHost(),
        );

        // Objets vides du document (`\stdClass`) gardés en `{}`.
        $response = $this->json($result['body'], 200, [], ['preserve_empty_objects' => true]);
        // Brouillon (réservé aux membres) : jamais en cache. Version publiée : `no-cache` = toujours
        // revalidée par l'ETag (304 sans corps si rien n'a changé), pour qu'une mise à jour
        // (update_artifact, promote_artifact) se voie dès le chargement suivant. Posé avant le 304,
        // qui reprend la même politique.
        $response->headers->set('Cache-Control', ($result['body']['draft'] ?? false) ? 'private, no-store' : 'public, no-cache');
        $response->setEtag($result['etag']);
        if ($response->isNotModified($request)) {
            return $response;
        }
        $response->headers->set('ETag', $result['etag']);

        return $response;
    }

    /**
     * Asset binaire d'un artefact (image, son, modèle 3D, JSON…) : mêmes droits de lecture que l'artefact.
     * Servi avec son type vérifié, `nosniff` et une CSP verrouillée ; `?v=<empreinte>` = cache immuable.
     */
    #[Route('/{slug}/assets/{name}', name: 'api_public_artifact_asset', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[a-z0-9][a-z0-9._-]{0,63}'])]
    public function asset(string $slug, string $name, Request $request): Response
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $asset = $this->artifacts->readPublicAsset(
            $slug,
            $name,
            $request->query->getString('k') ?: null,
            $user instanceof User ? $user : null,
        );

        $response = new Response();
        $response->setEtag($asset['sha256']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
        $response->headers->set('Accept-Ranges', 'bytes');
        // URL versionnée (?v=empreinte) d'un artefact public : l'asset ne change plus à cette adresse.
        $immutable = $asset['visibility'] === 'public' && $request->query->has('v') && str_starts_with($asset['sha256'], $request->query->getString('v')) && $request->query->getString('v') !== '';
        $response->headers->set('Cache-Control', $immutable ? 'public, max-age=31536000, immutable' : ($asset['visibility'] === 'public' ? 'public, max-age=60' : 'private, max-age=60'));
        if ($response->isNotModified($request)) {
            return $response;
        }

        $data = $asset['data'];
        $total = \strlen($data);
        $response->headers->set('Content-Type', $asset['contentType']);
        $range = $request->headers->get('Range');
        if ($range !== null && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') { // derniers N octets
                $start = max(0, $total - (int) $m[2]);
                $end = $total - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $total - 1 : min((int) $m[2], $total - 1);
            }
            if ($start > $end || $start >= $total) {
                $response->setStatusCode(Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE);
                $response->headers->set('Content-Range', 'bytes */'.$total);

                return $response;
            }
            $response->setStatusCode(Response::HTTP_PARTIAL_CONTENT);
            $response->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $total));
            $response->setContent(substr($data, $start, $end - $start + 1));

            return $response;
        }
        $response->setContent($data);

        return $response;
    }

    /**
     * Manifeste d'installation (PWA) d'un artefact : nom, couleurs et icônes tirés de `document.icon`,
     * `start_url` = la page de l'artefact (avec son jeton de lien). Lu par le viewer (`<link rel="manifest">`).
     */
    #[Route('/{slug}/manifest.webmanifest', name: 'api_public_artifact_manifest', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function manifest(string $slug, Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $k = $request->query->getString('k') ?: null;
        $result = $this->artifacts->publicRead($slug, $k, $user instanceof User ? $user : null, false, $request->getSchemeAndHttpHost());
        $body = $result['body'];
        $icon = ArtifactAppIcon::fromDocument($body['document'] ?? null);
        $title = trim((string) ($body['title'] ?? $slug)) ?: $slug;
        $start = $this->artifacts->publicUrl($slug, $k);
        $iconUrl = $request->getSchemeAndHttpHost().'/api/public/artifacts/'.rawurlencode($slug).'/icon.svg'.($k ? '?k='.rawurlencode($k) : '');
        $icons = [['src' => $iconUrl, 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any']];
        if ($icon['src'] !== null) {
            array_unshift($icons, ['src' => $icon['src'], 'sizes' => '512x512', 'purpose' => 'any']);
        }
        $manifest = [
            'id' => $this->artifacts->publicUrl($slug),
            'name' => mb_substr($title, 0, 60),
            'short_name' => mb_substr($title, 0, 12),
            'description' => mb_substr((string) ($body['description'] ?? ''), 0, 300),
            'start_url' => $start,
            'scope' => $this->artifacts->publicUrl($slug),
            'display' => 'standalone',
            'background_color' => $icon['background'],
            'theme_color' => $icon['background'],
            'icons' => $icons,
            // Captures d'application (fenêtre d'installation enrichie) : image de page large et format téléphone.
            'screenshots' => [
                ['src' => $this->pageImageUrl($request, $slug, $body, $k), 'sizes' => '1200x630', 'type' => 'image/png', 'form_factor' => 'wide', 'label' => mb_substr($title, 0, 60)],
                ['src' => $this->pageImageUrl($request, $slug, $body, $k, true), 'sizes' => '540x1170', 'type' => 'image/png', 'form_factor' => 'narrow', 'label' => mb_substr($title, 0, 60)],
            ],
        ];
        $response = $this->json($manifest);
        $response->headers->set('Content-Type', 'application/manifest+json');
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Cache-Control', 'public, max-age=300');

        return $response;
    }

    /**
     * Image de page d'un artefact (PNG 1200 × 630, `?f=narrow` : 540 × 1170) : `document.image.src` (redirection),
     * sinon capture du viewer (ou carte icône + titre), rendue une fois par version puis servie du cache.
     */
    #[Route('/{slug}/og.png', name: 'api_public_artifact_page_image', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function pageImage(string $slug, Request $request): Response
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $k = $request->query->getString('k') ?: null;
        $body = $this->artifacts->publicRead($slug, $k, $user instanceof User ? $user : null, false, $request->getSchemeAndHttpHost())['body'];
        $narrow = $request->query->getString('f') === 'narrow';
        $image = ArtifactPageImage::fromDocument($body['document'] ?? null);
        if ($image['src'] !== null && !$narrow) {
            $response = new RedirectResponse($image['src'], Response::HTTP_FOUND);
            $response->headers->set('Cache-Control', 'public, max-age=300');

            return $response;
        }
        set_time_limit(120);
        $file = $this->pageImage->png($body, $narrow, $this->artifacts->assetUrlPrefix($slug, $request->getSchemeAndHttpHost()));
        if ($file === null) {
            // Rendu indisponible : image générique du site Artefacts.
            $response = new RedirectResponse($this->siteUrl($slug).'/og.png', Response::HTTP_FOUND);
            $response->headers->set('Cache-Control', 'public, max-age=60');

            return $response;
        }
        $response = new BinaryFileResponse($file);
        $response->headers->set('Content-Type', 'image/png');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
        // L'adresse porte la version (?v=) : une nouvelle version change d'URL.
        $response->headers->set('Cache-Control', ($body['visibility'] ?? '') === 'public' ? 'public, max-age=86400' : 'private, max-age=3600');

        return $response;
    }

    /**
     * Page de partage d'un artefact pour les robots d'aperçu de liens (Slack, WhatsApp, Discord, X…), qui
     * n'exécutent pas le viewer : titre, description et image de page en balises Open Graph. Le site Artefacts
     * y envoie ces robots seulement (Caddy, `deploy/cohost/artifacts.caddy`) ; les visiteurs ont le viewer.
     */
    #[Route('/{slug}/share', name: 'api_public_artifact_share', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function share(string $slug, Request $request): Response
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $k = $request->query->getString('k') ?: null;
        $site = $this->siteUrl($slug);
        try {
            $body = $this->artifacts->publicRead($slug, $k, $user instanceof User ? $user : null, false, $request->getSchemeAndHttpHost())['body'];
        } catch (NotFoundHttpException) {
            $body = null;
        }
        $esc = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        if ($body === null) {
            // Artefact privé ou inconnu : rien n'en sort, aperçu générique du site.
            $title = 'Artefacts';
            $description = 'Pages interactives publiées par des agents IA via Tadaaa.';
            $url = $site.'/';
            $image = $site.'/og.png';
            $alt = 'Artefacts';
            $icon = null;
        } else {
            $title = trim((string) ($body['title'] ?? '')) ?: $slug;
            $description = trim((string) ($body['description'] ?? '')) ?: 'Un artefact publié sur Artefacts.';
            $url = $this->artifacts->publicUrl($slug, $k);
            $page = ArtifactPageImage::fromDocument($body['document'] ?? null);
            $image = $page['src'] ?? $this->pageImageUrl($request, $slug, $body, $k);
            $alt = $page['alt'] ?? $title;
            $icon = ArtifactAppIcon::fromDocument($body['document'] ?? null)['src']
                ?? $request->getSchemeAndHttpHost().'/api/public/artifacts/'.rawurlencode($slug).'/icon.svg'.($k ? '?k='.rawurlencode($k) : '');
        }
        $description = mb_strlen($description) > 300 ? rtrim(mb_substr($description, 0, 299)).'…' : $description;
        $meta = [
            ['property', 'og:type', 'website'],
            ['property', 'og:site_name', 'Artefacts'],
            ['property', 'og:title', $title],
            ['property', 'og:description', $description],
            ['property', 'og:url', $url],
            ['property', 'og:image', $image],
            ['property', 'og:image:alt', $alt],
            ['name', 'twitter:card', 'summary_large_image'],
            ['name', 'twitter:title', $title],
            ['name', 'twitter:description', $description],
            ['name', 'twitter:image', $image],
            ['name', 'twitter:image:alt', $alt],
            ['name', 'description', $description],
        ];
        if ($body !== null && ($page['src'] ?? null) === null) {
            $meta[] = ['property', 'og:image:type', 'image/png'];
            $meta[] = ['property', 'og:image:width', '1200'];
            $meta[] = ['property', 'og:image:height', '630'];
        }
        $html = "<!doctype html>\n<html lang=\"fr\">\n<head>\n<meta charset=\"utf-8\">\n<title>".$esc($title)."</title>\n";
        foreach ($meta as [$attr, $name, $content]) {
            $html .= '<meta '.$attr.'="'.$name.'" content="'.$esc($content).'">'."\n";
        }
        $html .= '<link rel="canonical" href="'.$esc($url).'">'."\n";
        if ($icon !== null) {
            $html .= '<link rel="icon" href="'.$esc($icon).'">'."\n";
        }
        $html .= "</head>\n<body>\n<h1>".$esc($title)."</h1>\n<p>".$esc($description)."</p>\n"
            .'<p><a href="'.$esc($url).'">'.$esc($url)."</a></p>\n</body>\n</html>\n";

        $response = new Response($html, $body === null ? Response::HTTP_NOT_FOUND : Response::HTTP_OK);
        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; img-src https:; base-uri 'none'");
        $response->headers->set('Cache-Control', $k !== null || $user instanceof User ? 'private, max-age=60' : 'public, max-age=300');

        return $response;
    }

    /**
     * Page d'un artefact sur le site Artefacts (Caddy y envoie `/<slug>`) : l'`index.html` du viewer avec
     * l'identité de l'artefact écrite dans le HTML (titre, description, canonique, Open Graph, données
     * structurées, couleurs, contenu lisible sans JavaScript), pour les moteurs de recherche, les aperçus de
     * liens et la première image. Artefact privé ou inconnu : coquille du site inchangée (le viewer, connecté,
     * peut encore l'afficher), jamais d'information sur l'artefact.
     */
    #[Route('/{slug}/page', name: 'api_public_artifact_shell', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function shell(string $slug, Request $request): Response
    {
        $index = $this->viewerDist !== null && $this->viewerDist !== '' ? @file_get_contents($this->viewerDist.'/index.html') : false;
        if (!\is_string($index) || $index === '') {
            throw new NotFoundHttpException('Viewer indisponible.');
        }
        $this->consumeRate($request);
        $k = $request->query->getString('k') ?: null;
        $lang = null;
        try {
            // Jamais de lecture authentifiée ici : la page est la même pour tous (cache partagé possible).
            $body = $this->artifacts->publicRead($slug, $k, null, false, $request->getSchemeAndHttpHost())['body'];
        } catch (NotFoundHttpException) {
            $body = null;
        }
        $html = $index;
        if ($body !== null) {
            $title = trim((string) ($body['title'] ?? '')) ?: $slug;
            $description = trim((string) ($body['description'] ?? ''));
            $description = mb_strlen($description) > 300 ? rtrim(mb_substr($description, 0, 299)).'…' : $description;
            $document = $body['document'] ?? null;
            // Page en plusieurs langues (`artifactPage.lang`) : rendue dans celle du navigateur.
            $lang = ArtifactSsr::pageLang($document, $request->headers->get('Accept-Language'));
            $image = ArtifactPageImage::fromDocument($document);
            $tags = array_column(\is_array($body['tags'] ?? null) ? $body['tags'] : [], 'name');
            $html = ArtifactPageShell::render($index, [
                'title' => $title,
                'description' => $description,
                'url' => $this->artifacts->publicUrl($slug, $k),
                'image' => $image['src'] ?? $this->pageImageUrl($request, $slug, $body, $k),
                'imageAlt' => $image['alt'] ?? $title,
                'imageSize' => ($image['src'] ?? null) === null ? [1200, 630] : null,
                'icon' => ArtifactAppIcon::fromDocument($document)['src']
                    ?? $request->getSchemeAndHttpHost().'/api/public/artifacts/'.rawurlencode($slug).'/icon.svg'.($k ? '?k='.rawurlencode($k) : ''),
                // Seuls les artefacts publics s'indexent ; « par lien » reste partageable sans apparaître.
                'indexable' => ($body['visibility'] ?? '') === 'public' && $k === null,
                // Fond de la page servie : la palette du cadre du viewer (fond de page ou du conteneur de page), jamais
                // une carte intérieure ni le fond de l'icône, qui peindraient en sombre une page au thème clair.
                'colors' => $this->ssr?->palette($slug, $document, $lang) ?? ArtifactPageShell::pageBackground($document),
                'updatedAt' => \is_string($body['updatedAt'] ?? null) ? $body['updatedAt'] : null,
                'siteUrl' => $this->siteUrl($slug),
                'type' => \in_array('Jeu', $tags, true) ? 'VideoGame' : 'CreativeWork',
                // Vue par défaut rendue sur le serveur (première image avant le viewer), en cache par document.
                'ssr' => $ssr = $this->ssr?->render($slug, $document, $lang),
                'loader' => $ssr === null ? $this->ssr?->loader() : null,
                // Polices du document dans <head> (même entrée en cache que le rendu) : pas de saut de typographie.
                'fonts' => $this->ssr?->fontHead($slug, $document, $lang),
                'data' => $this->inlineData($slug, $k, $body),
            ]);
        } elseif (($loader = $this->ssr?->loader()) !== null) {
            // Illisible sans le compte (privé, lien sans clé) : l'attente du viewer plutôt que le texte du site.
            $html = ArtifactPageShell::renderPending($index, $loader);
        }
        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
        // Coquille du viewer : toujours revalidée (les bundles changent à chaque déploiement), 304 sans corps.
        $response->headers->set('Cache-Control', 'no-cache');
        if ($lang !== null) {
            $response->setVary('Accept-Language', false);
        }
        $response->setEtag(sha1($html));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Lecture publique jointe à la page d'artefact (`<script id="artifact-data">`, lue une fois par le viewer) : même
     * JSON que `get()` pour un visiteur sans compte. Rien au-delà de `INLINE_MAX` octets (le viewer la demande alors).
     *
     * @param array<string, mixed> $body
     *
     * @return ?array{slug: string, k: ?string, json: string}
     */
    private function inlineData(string $slug, ?string $k, array $body): ?array
    {
        $json = (string) $this->json($body, 200, [], ['preserve_empty_objects' => true])->getContent();

        return $json !== '' && \strlen($json) <= self::INLINE_MAX ? ['slug' => $slug, 'k' => $k, 'json' => $json] : null;
    }

    /**
     * Pages de l'app Artefacts (`/`, `/demarrer`, `/admin…`, `/cloud…`, via Caddy, chemin en `?path=`) : index.html
     * du viewer avec la page rendue par le serveur. L'accueil reçoit la sélection publiée de la vitrine (collection
     * `vitrine` de l'artefact public `accueil-vitrine`) ; le compte vient du cookie indicateur `artifacts_account`
     * (adresse, sans jeton) : pages en mode connecté. Sans rendu : la coquille statique, comme avant.
     */
    #[Route('/_app', name: 'api_public_artifacts_app', methods: ['GET'])]
    public function app(Request $request): Response
    {
        $path = $request->query->getString('path', '/');
        if (!preg_match(self::APP_PATH, $path)) {
            throw new NotFoundHttpException('Page inconnue.');
        }
        $index = $this->viewerDist !== null && $this->viewerDist !== '' ? @file_get_contents($this->viewerDist.'/index.html') : false;
        if (!\is_string($index) || $index === '') {
            throw new NotFoundHttpException('Viewer indisponible.');
        }
        $this->consumeRate($request);
        $records = [];
        $slugs = [];
        if ($path === '/') {
            try {
                $records = $this->artifactData->readPublic(self::SHOWCASE_SLUG, self::SHOWCASE_COLLECTION);
            } catch (HttpExceptionInterface) {
                $records = [];
            }
            foreach ($records as $r) {
                foreach (\is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [] as $item) {
                    if (\is_array($item) && \is_string($item['slug'] ?? null)) {
                        $slugs[] = $item['slug'];
                    }
                }
            }
        }
        $hint = $request->cookies->get(self::ACCOUNT_COOKIE);
        $account = \is_string($hint) && $hint !== '' ? (preg_match(self::ACCOUNT_HINT, $hint) ? $hint : '1') : null;
        $page = $this->ssr?->renderApp([
            'path' => $path,
            'account' => $account,
            'records' => $records,
            'cards' => $slugs !== [] ? $this->artifacts->publicCards($slugs) : [],
            'apiBase' => $request->getSchemeAndHttpHost(),
        ]);
        $html = $page !== null ? ArtifactPageShell::renderApp($index, $page['html'], $page['head'], $path === '/') : $index;
        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
        // Page propre au compte du cookie : jamais en cache partagé.
        $response->headers->set('Cache-Control', $account !== null ? 'private, no-cache' : 'no-cache');
        $response->setVary(['Cookie']);
        $response->setEtag(sha1($html));
        $response->isNotModified($request);

        return $response;
    }

    /** Sitemap des artefacts publics en ligne (le site Artefacts le sert en `/sitemap-artefacts.xml`). */
    #[Route('/_sitemap.xml', name: 'api_public_artifact_sitemap', methods: ['GET'])]
    public function sitemap(Request $request): Response
    {
        $this->consumeRate($request);
        $esc = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_XML1, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($this->artifacts->publicSitemap() as $u) {
            $xml .= '  <url><loc>'.$esc($u['loc']).'</loc><lastmod>'.$esc($u['lastmod']).'</lastmod></url>'."\n";
        }
        $xml .= "</urlset>\n";
        $response = new Response($xml);
        $response->headers->set('Content-Type', 'application/xml; charset=utf-8');
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    }

    /** URL de l'image de page (versionnée : une nouvelle version change d'adresse et de cache). */
    private function pageImageUrl(Request $request, string $slug, array $body, ?string $k, bool $narrow = false): string
    {
        $q = ['v' => ($body['version'] ?? 0).'-'.substr(sha1((string) ($body['title'] ?? '').'|'.($body['description'] ?? '')), 0, 6)];
        if ($narrow) {
            $q['f'] = 'narrow';
        }
        if ($k !== null) {
            $q['k'] = $k;
        }

        return $request->getSchemeAndHttpHost().'/api/public/artifacts/'.rawurlencode($slug).'/og.png?'.http_build_query($q);
    }

    /** Origine du site Artefacts (sans « / » final). */
    private function siteUrl(string $slug): string
    {
        $url = $this->artifacts->publicUrl($slug);

        return substr($url, 0, -\strlen('/'.rawurlencode($slug)));
    }

    /** Icône SVG d'un artefact (emoji ou lettres sur un fond), pour l'onglet et l'installation. */
    #[Route('/{slug}/icon.svg', name: 'api_public_artifact_icon', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function icon(string $slug, Request $request): Response
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $result = $this->artifacts->publicRead($slug, $request->query->getString('k') ?: null, $user instanceof User ? $user : null, false, $request->getSchemeAndHttpHost());
        $body = $result['body'];
        $svg = ArtifactAppIcon::svg(ArtifactAppIcon::fromDocument($body['document'] ?? null), (string) ($body['title'] ?? $slug));
        $response = new Response($svg);
        $response->headers->set('Content-Type', 'image/svg+xml');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
        $response->headers->set('Cache-Control', 'public, max-age=300');

        return $response;
    }

    #[Route('/{slug}/meta', name: 'api_public_artifact_meta', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function meta(string $slug, Request $request): JsonResponse
    {
        $this->consumeRate($request);
        $user = $this->getUser();
        $body = $this->artifacts->publicMeta(
            $slug,
            $request->query->getString('k') ?: null,
            $user instanceof User ? $user : null,
        );

        $response = $this->json($body);
        $response->headers->set('Cache-Control', 'public, max-age=60');

        return $response;
    }

    #[Route('/{slug}/collections/{name}/records', name: 'api_public_artifact_intake_options', methods: ['OPTIONS'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[a-z][a-z0-9_]{0,63}'])]
    public function intakeOptions(): Response
    {
        return $this->options();
    }

    #[Route('/{slug}', name: 'api_public_artifact_options', methods: ['OPTIONS'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
    public function options(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function consumeRate(Request $request): void
    {
        $limiter = $this->artifactsPublicLimiter->create($request->getClientIp() ?: 'anon');
        if (!$limiter->consume(1)->isAccepted()) {
            throw $this->createAccessDeniedException('Trop de requêtes.');
        }
    }
}
