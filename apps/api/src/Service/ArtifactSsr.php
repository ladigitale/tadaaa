<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Rendu serveur de la vue par défaut d'un artefact pour sa page (`PublicArtifactController::shell`) : HTML
 * Declarative Shadow DOM des composants Concorde, produit par le module du viewer (`ssr/ssr.mjs` de
 * RENDER_VIEWER_DIST) via tools/render-artifact/ssr-artifact.mjs, affiché jusqu'à ce que le viewer ait rendu
 * la vue. Un rendu par document (et par build du viewer), gardé dans var/ssr ; un échec, un document refusé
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

    /** HTML de la vue par défaut de `document` (déjà résolu pour le public), ou null. */
    public function render(string $slug, mixed $document): ?string
    {
        $module = (string) $this->viewerDist.'/ssr/ssr.mjs';
        if ($this->viewerDist === null || $this->viewerDist === '' || !is_file($module) || !is_file($this->toolDir.'/ssr-artifact.mjs')) {
            return null;
        }
        $payload = json_encode(['document' => $document], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($payload === false) {
            return null;
        }
        // Clé : document servi + build du viewer (un déploiement d'artifacts refait les rendus).
        $key = sha1($slug."\n".$payload."\n".(string) @filemtime($module).'-'.(string) @filesize($module));
        $file = $this->cacheDir.'/'.$key.'.html';
        if (is_file($file)) {
            $html = (string) @file_get_contents($file);

            return $html !== '' ? $html : null;
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            return null;
        }
        // Un seul rendu à la fois par document : les autres requêtes attendent son résultat.
        $lock = @fopen($file.'.lock', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            flock($lock, LOCK_EX);
            if (is_file($file)) {
                $html = (string) @file_get_contents($file);

                return $html !== '' ? $html : null;
            }
            $html = $this->run($payload);
            file_put_contents($file.'.tmp', $html ?? '');
            rename($file.'.tmp', $file);
            if (random_int(1, 50) === 1) {
                $this->purge();
            }

            return $html;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($file.'.lock');
        }
    }

    private function run(string $payload): ?string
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

        return $html !== null && $html !== '' && \strlen($html) <= self::MAX_HTML_BYTES ? $html : null;
    }

    /** Retire les rendus de plus de RETENTION_S (anciennes versions, anciens builds ; refaits à la demande). */
    public function purge(): void
    {
        $limit = time() - self::RETENTION_S;
        foreach (glob($this->cacheDir.'/*.html') ?: [] as $f) {
            if ((int) @filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }
}
