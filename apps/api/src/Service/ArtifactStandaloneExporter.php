<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ArtifactVisibility;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * App autonome d'un artefact (un fichier HTML qui marche hors ligne et se met à jour en ligne quand
 * l'artefact est public ou par lien) : construite par l'exporteur du viewer dans Chromium headless
 * (tools/render-artifact/export-standalone.mjs), avec les données lisibles par l'utilisateur, puis
 * gardée RETENTION_S secondes derrière une adresse de téléchargement non devinable (outil MCP
 * `export_standalone_app`, route `api_public_standalone_download`).
 */
final class ArtifactStandaloneExporter
{
    public const TIMEOUT_S = 150;
    public const RETENTION_S = 86400;
    /** Assets embarqués au plus, un par un (comme le bouton « Télécharger l'app » du viewer). */
    private const MAX_ASSET_BYTES = 25 * 1024 * 1024;
    private const MAX_FILE_BYTES = 128 * 1024 * 1024;
    private const MAX_COLLECTION_ROWS = 5000;

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly ArtifactDataService $artifactData,
        #[Autowire('%kernel.project_dir%/tools/render-artifact')]
        private readonly string $toolDir,
        #[Autowire('%kernel.project_dir%/var/standalone')]
        private readonly string $storeDir,
        #[Autowire('%env(default::RENDER_VIEWER_DIST)%')]
        private readonly ?string $viewerDist = null,
        #[Autowire('%env(default::RENDER_CHROME)%')]
        private readonly ?string $chrome = null,
        #[Autowire('%env(default::SIMULATE_STORE_NODE)%')]
        private readonly ?string $nodeBinary = null,
        #[Autowire('%env(default::RENDER_ALLOWED_HOSTS)%')]
        private readonly ?string $allowedHosts = null,
        #[Autowire('%env(default::ARTIFACT_ASSETS_BASE_URL)%')]
        private readonly ?string $apiBaseUrl = null,
        private readonly ?RequestStack $requests = null,
    ) {
    }

    public function available(): ?string
    {
        if (!is_file($this->toolDir.'/export-standalone.mjs') || !is_dir($this->toolDir.'/node_modules/playwright-core')) {
            return 'Export indisponible (dépendances Node non installées sur ce serveur).';
        }
        $dist = (string) $this->viewerDist;
        if ($dist === '' || !is_file($dist.'/standalone/manifest.json')) {
            return 'Export indisponible (RENDER_VIEWER_DIST : viewer construit sans pack autonome).';
        }

        return null;
    }

    /**
     * @return array<string, mixed> {url, filename, sizeBytes, version, visibility, updatesOnline, addons, expiresAt, steps, …}
     */
    public function export(User $user, string $idOrSlug, ?string $theme = null): array
    {
        if (($why = $this->available()) !== null) {
            throw new ServiceUnavailableHttpException(null, $why);
        }
        // Droits : lecture membre (un artefact privé s'exporte aussi, mais ne se mettra pas à jour seul).
        $detail = $this->artifacts->getForUser($user, $idOrSlug);
        $slug = (string) $detail['slug'];
        $entity = $this->artifacts->findArtifactEntity($slug);
        $visibility = $entity->getVisibility();
        $linkToken = $visibility === ArtifactVisibility::Link ? $entity->getLinkToken() : null;

        $work = sys_get_temp_dir().'/standalone-'.bin2hex(random_bytes(6));
        if (!@mkdir($work.'/data/collections', 0700, true) || !@mkdir($work.'/data/assets', 0700, true)) {
            throw new ServiceUnavailableHttpException(null, 'Dossier temporaire indisponible.');
        }
        try {
            // Version en ligne, telle que le public la lit (URL d'assets résolues sur l'hôte public de l'API).
            $public = $this->artifacts->publicRead($slug, $linkToken, $user, false, $this->baseUrl());
            $body = $public['body'];
            $body['canWrite'] = false;
            $body['draft'] = false;
            file_put_contents($work.'/data/artifact.json', json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

            foreach (\is_array($body['collections'] ?? null) ? $body['collections'] : [] as $name) {
                if (!\is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
                    continue;
                }
                try {
                    $rows = $this->artifactData->readPublic($slug, $name, $linkToken, null, $user, null, self::MAX_COLLECTION_ROWS);
                } catch (HttpExceptionInterface) {
                    $rows = [];
                }
                file_put_contents($work.'/data/collections/'.$name.'.json', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
            }

            $assetNames = [];
            foreach ($this->artifacts->listAssets($user, $slug) as $asset) {
                $name = (string) $asset['name'];
                if ((int) $asset['sizeBytes'] > self::MAX_ASSET_BYTES || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $name)) {
                    continue;
                }
                try {
                    $read = $this->artifacts->readPublicAsset($slug, $name, $linkToken, $user);
                } catch (HttpExceptionInterface) {
                    continue;
                }
                file_put_contents($work.'/data/assets/'.$name, $read['data']);
                file_put_contents($work.'/data/assets/'.$name.'.type', $read['contentType']);
                $assetNames[] = $name;
            }

            $request = array_filter([
                'slug' => $slug,
                'linkToken' => $linkToken,
                'theme' => $theme,
                'assetNames' => $assetNames,
                'dataDir' => $work.'/data',
                'outDir' => $work.'/out',
            ], static fn (mixed $v): bool => $v !== null);
            $env = ['PATH' => (string) getenv('PATH'), 'HOME' => $work, 'RENDER_VIEWER_DIST' => (string) $this->viewerDist];
            if ($this->allowedHosts !== null && trim($this->allowedHosts) !== '') {
                $env['RENDER_ALLOWED_HOSTS'] = $this->allowedHosts;
            }
            $chrome = $this->chrome ?: (is_file('/usr/bin/chromium') ? '/usr/bin/chromium' : '');
            if ($chrome !== '') {
                $env['CHROME_PATH'] = $chrome;
            }
            @set_time_limit(self::TIMEOUT_S + 60);
            $run = SubprocessRunner::run(
                [$this->nodeBinary ?: 'node', '--max-old-space-size=512', $this->toolDir.'/export-standalone.mjs'],
                $this->toolDir,
                (string) json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                self::TIMEOUT_S,
                65536,
                $env,
            );
            if ($run['status'] === 'spawn') {
                throw new ServiceUnavailableHttpException(null, 'Node introuvable sur ce serveur.');
            }
            if ($run['status'] === 'timeout') {
                return ['ok' => false, 'errors' => [sprintf('Délai dépassé (%d s).', self::TIMEOUT_S)]];
            }
            $out = json_decode($run['stdout'], true);
            if (!\is_array($out)) {
                return ['ok' => false, 'errors' => ['Export : sortie invalide.'.($run['stderr'] !== '' ? ' '.mb_substr(trim($run['stderr']), 0, 300) : '')]];
            }
            $file = $work.'/out/app.html';
            if (($out['ok'] ?? false) !== true || !is_file($file)) {
                return ['ok' => false, 'errors' => \is_array($out['errors'] ?? null) && $out['errors'] !== [] ? $out['errors'] : ['Export échoué.']];
            }
            $size = (int) filesize($file);
            if ($size > self::MAX_FILE_BYTES) {
                return ['ok' => false, 'errors' => [sprintf('Fichier trop lourd (%d Mo).', intdiv($size, 1048576))]];
            }

            $this->purge();
            if (!is_dir($this->storeDir) && !@mkdir($this->storeDir, 0700, true)) {
                throw new ServiceUnavailableHttpException(null, 'Stockage des exports indisponible.');
            }
            $token = bin2hex(random_bytes(24));
            $filename = preg_match('/^[a-z0-9][a-z0-9-]{0,80}-v\d+\.html$/', (string) ($out['filename'] ?? '')) ? (string) $out['filename'] : $slug.'.html';
            if (!@rename($file, $this->storeDir.'/'.$token.'.html') && !@copy($file, $this->storeDir.'/'.$token.'.html')) {
                throw new ServiceUnavailableHttpException(null, 'Stockage des exports indisponible.');
            }
            $expires = time() + self::RETENTION_S;
            file_put_contents($this->storeDir.'/'.$token.'.json', json_encode(['filename' => $filename, 'slug' => $slug, 'expiresAt' => $expires]));

            $updates = $visibility === ArtifactVisibility::Public || $visibility === ArtifactVisibility::Link;

            return [
                'ok' => true,
                'url' => rtrim($this->baseUrl() ?? '', '/').'/api/public/standalone/'.$token,
                'filename' => $filename,
                'sizeBytes' => $size,
                'version' => $out['version'] ?? $body['version'] ?? null,
                'visibility' => $visibility->value,
                'updatesOnline' => $updates,
                'assets' => \count($assetNames),
                'addons' => $out['addons'] ?? [],
                'expiresAt' => date(\DateTimeInterface::ATOM, $expires),
                'note' => $updates
                    ? 'Le fichier marche hors ligne ; ouvert en ligne, il charge la dernière version publiée.'
                    : 'Le fichier marche hors ligne ; artefact privé : il garde cette version.',
                'blockedRequests' => $out['blockedRequests'] ?? [],
            ];
        } finally {
            self::removeTree($work);
        }
    }

    /**
     * Fichier d'un export encore valide : {path, filename} ou null (jeton inconnu ou expiré).
     *
     * @return array{path: string, filename: string}|null
     */
    public function find(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents($this->storeDir.'/'.$token.'.json'), true);
        $path = $this->storeDir.'/'.$token.'.html';
        if (!\is_array($meta) || !is_file($path) || (int) ($meta['expiresAt'] ?? 0) < time()) {
            return null;
        }

        return ['path' => $path, 'filename' => (string) ($meta['filename'] ?? 'app.html')];
    }

    /** Retire les exports expirés. */
    public function purge(): void
    {
        foreach (glob($this->storeDir.'/*.json') ?: [] as $metaFile) {
            $meta = json_decode((string) @file_get_contents($metaFile), true);
            if (!\is_array($meta) || (int) ($meta['expiresAt'] ?? 0) < time()) {
                @unlink(substr($metaFile, 0, -5).'.html');
                @unlink($metaFile);
            }
        }
    }

    private function baseUrl(): ?string
    {
        if ($this->apiBaseUrl !== null && str_starts_with($this->apiBaseUrl, 'http')) {
            return rtrim($this->apiBaseUrl, '/');
        }

        return $this->requests?->getMainRequest()?->getSchemeAndHttpHost();
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
