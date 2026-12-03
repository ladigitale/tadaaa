<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ArtifactVisibility;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Sources d'API des artefacts publiés : `data.sources.<x> = {api, endpoint, pathParams?, params?, vary?, key?, refresh?}`.
 *
 * Le viewer demande une source par son nom ; la déclaration est relue dans la version en ligne du document
 * (jamais fournie par le visiteur), le visiteur ne règle que les paramètres listés dans `vary`, l'URL est
 * construite par le catalogue ({@see ArtifactApisCatalog}) et l'appel passe par {@see PublicApiFetcher}
 * (hôte fixe, GET, pas de réseau privé, taille et délai bornés, cache partagé entre visiteurs).
 * Mêmes droits de lecture que l'artefact (public, lien `k`, membre).
 */
final class ArtifactApiSourceService
{
    public function __construct(
        private readonly ArtifactRepository $artifacts,
        private readonly ArtifactVersionRepository $versions,
        private readonly DatasetAccessService $access,
        private readonly ArtifactApisCatalog $catalog,
        private readonly PublicApiFetcher $fetcher,
    ) {
    }

    /**
     * Réponse JSON de l'API pour la source `$name`, telle quelle (la partie `key` est choisie par le viewer).
     *
     * @param array<string, mixed> $visitor valeurs des paramètres de `vary`
     */
    public function read(string $slug, ?string $linkToken, ?User $user, string $name, array $visitor): mixed
    {
        return $this->fetch($this->declaredSource($slug, $linkToken, $user, $name), $visitor);
    }

    /**
     * Appelle l'API d'une déclaration de source (`{api, endpoint, params, pathParams, vary}`), sans contrôle
     * d'accès : réservé à une déclaration déjà lue (document en ligne, ou rendu d'un brouillon).
     *
     * @param array<string, mixed> $src
     * @param array<string, mixed> $visitor valeurs des paramètres de `vary`
     */
    public function fetch(array $src, array $visitor = []): mixed
    {
        try {
            $built = $this->catalog->buildSourceUrl($src, $visitor);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage());
        }

        try {
            $res = $this->fetcher->get($built['url'], $built['host']);
        } catch (HttpClientException|\RuntimeException $e) {
            throw new HttpException(502, 'Appel de l’API impossible : '.$e->getMessage());
        }
        if ($res['status'] >= 400) {
            throw new HttpException(502, sprintf('L’API a répondu %d.', $res['status']));
        }
        try {
            return json_decode($res['body'], false, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(502, 'L’API n’a pas renvoyé de JSON.');
        }
    }

    /** @return array<string, mixed> */
    private function declaredSource(string $slug, ?string $linkToken, ?User $user, string $name): array
    {
        $artifact = $this->artifacts->findOneBySlug($slug);
        if ($artifact === null) {
            throw new NotFoundHttpException('Artefact introuvable.');
        }
        $vis = $artifact->getVisibility();
        $open = $vis === ArtifactVisibility::Public
            || ($vis === ArtifactVisibility::Link && $artifact->getLinkToken() !== null && $linkToken !== null && hash_equals($artifact->getLinkToken(), $linkToken))
            || ($user !== null && $this->access->getRole($user, $artifact->getDataset()) !== null);
        if (!$open) {
            throw new NotFoundHttpException('Artefact introuvable.');
        }
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getLiveVersion());
        $src = $version?->getDocument()['data']['sources'][$name] ?? null;
        if (!\is_array($src) || !\is_string($src['api'] ?? null)) {
            throw new NotFoundHttpException('Source d’API introuvable.');
        }

        return $src;
    }
}
