<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Rendu serveur de la vue par défaut d'un artefact pour sa page (`PublicArtifactController::shell`), et des pages
 * de l'app (`PublicArtifactController::app`) : HTML
 * Declarative Shadow DOM des composants Concorde, produit par le module du viewer (`ssr/ssr.mjs` de
 * RENDER_VIEWER_DIST) via tools/render-artifact/ssr-artifact.mjs, affiché jusqu'à ce que le viewer ait rendu
 * la vue. Un rendu par entrée (et par build du viewer), gardé dans var/ssr ; un échec, un document refusé
 * ou un HTML trop lourd sont gardés aussi (fichier vide) : la page reste alors celle d'avant.
 */
final class ArtifactSsr
{
    public const TIMEOUT_S = 10;
    /** Au-delà, pas de rendu serveur (styles répétés dans chaque shadow root ; ~5 % une fois compressé). */
    public const MAX_HTML_BYTES = 1572864;
    private const RETENTION_S = 30 * 86400;

    public function __construct(
        #[Autowire('%kernel.project_dir%/tools/render-artifact')]
        private readonly string $toolDir,
        #[Autowire('%kernel.project_dir%/var/ssr')]
        private readonly string $cacheDir,
        #[Autowire('%env(default::RENDER_VIEWER_DIST)%')]
        private readonly ?string $viewerDist = null,
        #[Autowire('%env(default::SIMULATE_STORE_NODE)%')]
        private readonly ?string $nodeBinary = null,
    ) {
    }

    /**
     * Langue dans laquelle rendre la page : la première demandée par le navigateur, en deux lettres, quand le document
     * lit `artifactPage` (langue du lecteur) ; null sinon (un seul rendu pour tous).
     */
    public static function pageLang(mixed $document, ?string $accept): ?string
    {
        if ($accept === null || !preg_match('/^\s*([a-z]{2})(?![a-z])/i', $accept, $m)) {
            return null;
        }

        return str_contains((string) json_encode($document), '"artifactPage"') ? strtolower($m[1]) : null;
    }

    /** HTML de la vue par défaut de `document` (déjà résolu pour le public), ou null. */
    public function render(string $slug, mixed $document, ?string $lang = null): ?string
    {
        $out = $this->cached($slug, ['document' => $document] + ($lang !== null ? ['lang' => $lang] : []));

        return \is_string($out['html'] ?? null) ? $out['html'] : null;
    }

    /**
     * Balises <head> des polices de `document` (`fontHead` du module : feuilles Google Fonts, préchargement des
     * `fontFiles`), données même quand la vue n'est pas rendue ; même entrée en cache que `render`. Vide si rien.
     */
    public function fontHead(string $slug, mixed $document, ?string $lang = null): string
    {
        $out = $this->cached($slug, ['document' => $document] + ($lang !== null ? ['lang' => $lang] : []));

        return \is_string($out['head'] ?? null) ? $out['head'] : '';
    }

    /**
     * Fond et encre de la page (`pagePalette` du module, la règle du cadre du viewer) : `page.background`, sinon le
     * fond du conteneur de page ; null si le document n'en impose pas (la page suit le thème du lecteur).
     *
     * @return ?array{bg: string, ink: string}
     */
    public function palette(string $slug, mixed $document, ?string $lang = null): ?array
    {
        $p = $this->cached($slug, ['document' => $document] + ($lang !== null ? ['lang' => $lang] : []))['palette'] ?? null;

        return \is_array($p) && \is_string($p['bg'] ?? null) && \is_string($p['ink'] ?? null) ? ['bg' => $p['bg'], 'ink' => $p['ink']] : null;
    }

    /**
     * Attente du viewer rendue par le module (`renderLoader` : `<artifact-loader>` inerte), une fois par build :
     * première image des pages d'artefact que le serveur ne rend pas. Null si le module ne la connaît pas.
     */
    public function loader(): ?string
    {
        $out = $this->cached('_loader', ['loader' => true]);

        return \is_string($out['html'] ?? null) ? $out['html'] : null;
    }

    /**
     * Page de l'app Artefacts (`renderApp` du module : `/`, `/demarrer`, `/admin…`, `/cloud…`) : `{html, head}`,
     * ou null (page non rendue, échec). `account` : adresse du cookie indicateur, `null` si pas connecté.
     *
     * @param array{path: string, account: ?string, records: array<mixed>, cards: array<mixed>, apiBase: string} $input
     *
     * @return ?array{html: string, head: string}
     */
    public function renderApp(array $input): ?array
    {
        $out = $this->cached('_app', ['app' => $input]);
        if (!\is_string($out['html'] ?? null)) {
            return null;
        }

        return ['html' => $out['html'], 'head' => \is_string($out['head'] ?? null) ? $out['head'] : ''];
    }

    /**
     * Rendu par le module du viewer, en cache par entrée et par build (`{html, head?}` en JSON ; vide si rien).
     *
     * @param array<string, mixed> $request
     *
     * @return ?array<string, mixed>
     */
    private function cached(string $slug, array $request): ?array
    {
        $module = (string) $this->viewerDist.'/ssr/ssr.mjs';
        if ($this->viewerDist === null || $this->viewerDist === '' || !is_file($module) || !is_file($this->toolDir.'/ssr-artifact.mjs')) {
            return null;
        }
        $payload = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($payload === false) {
            return null;
        }
        // Clé : entrée + build du viewer (un déploiement d'artifacts refait les rendus).
        $key = sha1($slug."\n".$payload."\n".(string) @filemtime($module).'-'.(string) @filesize($module));
        $file = $this->cacheDir.'/'.$key.'.json';
        if (is_file($file)) {
            return self::decode((string) @file_get_contents($file));
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            return null;
        }
        // Un seul rendu à la fois par entrée : les autres requêtes attendent son résultat.
        $lock = @fopen($file.'.lock', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            flock($lock, LOCK_EX);
            if (is_file($file)) {
                return self::decode((string) @file_get_contents($file));
            }
            $out = $this->run($payload);
            file_put_contents($file.'.tmp', $out !== null ? (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
            rename($file.'.tmp', $file);
            if (random_int(1, 50) === 1) {
                $this->purge();
            }

            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($file.'.lock');
        }
    }

    /** @return ?array<string, mixed> */
    private static function decode(string $json): ?array
    {
        $out = $json !== '' ? json_decode($json, true) : null;

        return \is_array($out) ? $out : null;
    }

    /** @return ?array{html?: string, head?: string, palette?: array<mixed>} */
    private function run(string $payload): ?array
    {
        $run = SubprocessRunner::run(
            [$this->nodeBinary ?: 'node', '--max-old-space-size=256', $this->toolDir.'/ssr-artifact.mjs'],
            $this->toolDir,
            $payload,
            self::TIMEOUT_S,
            self::MAX_HTML_BYTES + 65536,
            ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir(), 'RENDER_VIEWER_DIST' => (string) $this->viewerDist],
        );
        if ($run['status'] !== 'ok') {
            return null;
        }
        $out = json_decode($run['stdout'], true);
        $html = \is_array($out) && \is_string($out['html'] ?? null) ? $out['html'] : null;
        $head = \is_array($out) && \is_string($out['head'] ?? null) && \strlen($out['head']) <= 65536 ? $out['head'] : null;
        $palette = \is_array($out) && \is_array($out['palette'] ?? null) ? $out['palette'] : null;
        // Vue non rendue (scène, trop lourde…) : polices et palette du document servent encore à la page.
        $result = array_filter(['head' => $head ?: null, 'palette' => $palette], static fn (mixed $v): bool => $v !== null);
        if ($html !== null && $html !== '' && \strlen($html) <= self::MAX_HTML_BYTES) {
            $result = ['html' => $html] + $result;
        }

        return $result !== [] ? $result : null;
    }

    /** Retire les rendus de plus de RETENTION_S (anciennes versions, anciens builds ; refaits à la demande). */
    public function purge(): void
    {
        $limit = time() - self::RETENTION_S;
        foreach ([...(glob($this->cacheDir.'/*.json') ?: []), ...(glob($this->cacheDir.'/*.html') ?: [])] as $f) {
            if ((int) @filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }
}
