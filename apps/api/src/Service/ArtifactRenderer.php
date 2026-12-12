<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Rend un document dans le vrai viewer (Chromium headless via tools/render-artifact) et
 * rapporte erreurs console / page, requêtes en échec, fps et capture (outil MCP `render_artifact`).
 *
 * Config : RENDER_VIEWER_DIST = dossier dist/ du viewer construit (ladigitale/artifacts) ;
 * RENDER_CHROME = exécutable Chromium (défaut : celui de Playwright, ou /usr/bin/chromium).
 */
final class ArtifactRenderer
{
    public const TIMEOUT_S = 45;
    public const MAX_OUTPUT = 262144;
    public const MAX_REQUEST = 2097152;
    private const MAX_SHOT_BYTES = 1500000;
    /** Captures intermédiaires renvoyées au plus (en plus de la finale). */
    private const MAX_SHOTS = 3;
    /** Sources d'API (`data.sources.<x>.api`) appelées pour un rendu, au plus. */
    private const MAX_API_SOURCES = 8;
    /** Temps total accordé à ces appels avant de lancer le navigateur (s). */
    private const API_SOURCES_BUDGET_S = 15;

    public function __construct(
        #[Autowire('%kernel.project_dir%/tools/render-artifact')]
        private readonly string $toolDir,
        #[Autowire('%env(default::RENDER_VIEWER_DIST)%')]
        private readonly ?string $viewerDist = null,
        #[Autowire('%env(default::RENDER_CHROME)%')]
        private readonly ?string $chrome = null,
        #[Autowire('%env(default::SIMULATE_STORE_NODE)%')]
        private readonly ?string $nodeBinary = null,
        private readonly ?ArtifactScriptsCatalog $scriptsCatalog = null,
        /** Hôtes https que le navigateur de rendu peut joindre (vide = liste par défaut de l'outil). */
        #[Autowire('%env(default::RENDER_ALLOWED_HOSTS)%')]
        private readonly ?string $allowedHosts = null,
        private readonly ?ArtifactApiSourceService $apiSources = null,
    ) {
    }

    public function available(): ?string
    {
        if (!is_file($this->toolDir.'/render-artifact.mjs') || !is_dir($this->toolDir.'/node_modules/playwright-core')) {
            return 'Rendu indisponible (dépendances Node non installées sur ce serveur).';
        }
        if ($this->viewerDist === null || $this->viewerDist === '' || !is_file($this->viewerDist.'/index.html')) {
            return 'Rendu indisponible (RENDER_VIEWER_DIST : viewer construit introuvable).';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $request {document, view?, viewport?, steps?, settleMs?, fps?}
     *
     * @return array{result: array<string, mixed>, png: ?string, shots?: list<string>} png = capture finale en
     *                                                                             base64 ; shots = captures intermédiaires
     *                                                                             (`{"shot": "nom"}`), dans l'ordre
     */
    public function render(array $request): array
    {
        if (($why = $this->available()) !== null) {
            return ['result' => ['ok' => false, 'errors' => [$why]], 'png' => null];
        }
        // max_execution_time (30 s en production, temps réel sous FrankenPHP) couperait la requête avant
        // le délai du rendu : sources d'API, navigateur, puis lecture des captures.
        @set_time_limit(self::API_SOURCES_BUDGET_S + self::TIMEOUT_S + 30);
        $dir = sys_get_temp_dir().'/render-'.bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true)) {
            return ['result' => ['ok' => false, 'errors' => ['Dossier temporaire indisponible.']], 'png' => null];
        }
        try {
            $request['outDir'] = $dir;
            // Le script rend son rapport partiel avant que ce délai ne le coupe.
            $request['deadlineMs'] = (self::TIMEOUT_S - 5) * 1000;
            // Bibliothèques du catalogue déclarées par le document ("scripts": ["maplibre"]…) : résolues ici,
            // comme pour le viewer public, et seules ces URL CDN exactes sont autorisées par l'outil de rendu.
            $doc = self::documentArray($request['document'] ?? null);
            $request['scriptAssets'] = $this->scriptsCatalog && \is_array($doc)
                ? $this->scriptsCatalog->resolve($doc['scripts'] ?? null)['assets']
                : [];
            // Sources d'API : appelées ici (le navigateur de rendu n'a pas d'accès externe), avec leurs valeurs
            // fixes ; l'outil sert ces réponses à la page. Fichier à part : une réponse peut peser 400 Ko.
            $apiSources = $this->apiSourceResponses($doc);
            if ($apiSources !== []) {
                $file = $dir.'/api-sources.json';
                file_put_contents($file, json_encode($apiSources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
                $request['apiSourcesFile'] = $file;
            }
            $payload = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($payload === false || \strlen($payload) > self::MAX_REQUEST) {
                return ['result' => ['ok' => false, 'errors' => ['Requête illisible ou trop volumineuse.']], 'png' => null];
            }
            $env = ['PATH' => (string) getenv('PATH'), 'HOME' => $dir, 'RENDER_VIEWER_DIST' => (string) $this->viewerDist];
            if ($this->allowedHosts !== null && trim($this->allowedHosts) !== '') {
                $env['RENDER_ALLOWED_HOSTS'] = $this->allowedHosts;
            }
            $chrome = $this->chrome ?: (is_file('/usr/bin/chromium') ? '/usr/bin/chromium' : '');
            if ($chrome !== '') {
                $env['CHROME_PATH'] = $chrome;
            }
            $run = SubprocessRunner::run(
                [$this->nodeBinary ?: 'node', '--max-old-space-size=256', $this->toolDir.'/render-artifact.mjs'],
                $this->toolDir,
                $payload,
                self::TIMEOUT_S,
                self::MAX_OUTPUT,
                $env,
            );
            if ($run['status'] === 'spawn') {
                return ['result' => ['ok' => false, 'errors' => ['Node introuvable sur ce serveur.']], 'png' => null];
            }
            if ($run['status'] === 'timeout') {
                return ['result' => ['ok' => false, 'errors' => [sprintf('Délai dépassé (%d s) : page trop lente ou bloquée.', self::TIMEOUT_S)]], 'png' => null];
            }
            $decoded = json_decode($run['stdout'], true);
            if (!\is_array($decoded)) {
                return ['result' => ['ok' => false, 'errors' => ['Rendu : sortie invalide.'.($run['stderr'] !== '' ? ' '.mb_substr(trim($run['stderr']), 0, 300) : '')]], 'png' => null];
            }
            $png = null;
            $final = $dir.'/final.png';
            if (is_file($final) && filesize($final) <= self::MAX_SHOT_BYTES) {
                $png = base64_encode((string) file_get_contents($final));
            }
            // Captures intermédiaires demandées par des étapes {"shot": "nom"} : renvoyées aussi (avant la
            // finale), dans la limite de MAX_SHOTS ; les noms restent dans le rapport, pas les chemins.
            $shots = [];
            $names = [];
            foreach (\is_array($decoded['screenshots'] ?? null) ? $decoded['screenshots'] : [] as $file) {
                if (!\is_string($file) || basename($file) === 'final.png' || \count($shots) >= self::MAX_SHOTS) {
                    continue;
                }
                $local = $dir.'/'.basename($file);
                if (is_file($local) && filesize($local) <= self::MAX_SHOT_BYTES) {
                    $shots[] = base64_encode((string) file_get_contents($local));
                    $names[] = basename($file, '.png');
                }
            }
            // Les chemins de captures sont locaux au serveur : on ne les expose pas.
            $decoded['screenshots'] = \count($decoded['screenshots'] ?? []);
            $decoded['screenshotIncluded'] = $png !== null;
            if ($names !== []) {
                $decoded['shotsIncluded'] = [...$names, ...($png !== null ? ['final'] : [])];
            }

            return ['result' => $decoded, 'png' => $png, 'shots' => $shots];
        } finally {
            self::removeTree($dir);
        }
    }

    /**
     * Le document en tableaux : l'outil MCP le passe en objets (json_decode sans tableaux, pour garder `{}`
     * distinct de `[]` jusqu'au viewer), le catalogue de scripts et les sources d'API le lisent en tableaux.
     *
     * @return array<string, mixed>|null
     */
    private static function documentArray(mixed $doc): ?array
    {
        if (\is_object($doc)) {
            $doc = json_decode((string) json_encode($doc), true);
        }

        return \is_array($doc) ? $doc : null;
    }

    /**
     * Réponse de chaque source d'API du document, appelée avec ses valeurs fixes (`params`, `pathParams`) :
     * `{nom: {data} | {error, status}, fixed: {param de vary: valeur fixe}}`.
     *
     * @return array<string, array<string, mixed>>
     */
    private function apiSourceResponses(mixed $doc): array
    {
        $sources = \is_array($doc) ? ($doc['data']['sources'] ?? null) : null;
        if ($this->apiSources === null || !\is_array($sources)) {
            return [];
        }
        $out = [];
        $deadline = microtime(true) + self::API_SOURCES_BUDGET_S;
        foreach ($sources as $name => $src) {
            if (!\is_array($src) || !\is_string($src['api'] ?? null)) {
                continue;
            }
            $fixed = [];
            foreach (array_keys(\is_array($src['vary'] ?? null) ? $src['vary'] : []) as $param) {
                $value = $src['params'][$param] ?? $src['pathParams'][$param] ?? null;
                if (\is_scalar($value) && (string) $value !== '') {
                    $fixed[(string) $param] = (string) $value;
                }
            }
            if (\count($out) >= self::MAX_API_SOURCES || microtime(true) > $deadline) {
                $out[(string) $name] = ['error' => sprintf('Non appelée par le rendu (%d sources d’API au plus, %d s en tout).', self::MAX_API_SOURCES, self::API_SOURCES_BUDGET_S), 'status' => 503, 'fixed' => $fixed];
                continue;
            }
            try {
                $out[(string) $name] = ['data' => $this->apiSources->fetch($src), 'fixed' => $fixed];
            } catch (HttpExceptionInterface $e) {
                $out[(string) $name] = ['error' => $e->getMessage(), 'status' => $e->getStatusCode(), 'fixed' => $fixed];
            }
        }

        return $out;
    }

    private static function removeTree(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
