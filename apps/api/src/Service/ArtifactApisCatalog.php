<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Catalogue d'APIs publiques sans clé que l'agent de l'atelier peut interroger
 * (config/artifacts/apis-catalog.json).
 *
 * Garanties : l'agent ne fournit jamais d'URL. L'hôte (https) vient du catalogue, le chemin
 * est un modèle du catalogue dont les `{variables}` sont encodées, les paramètres de requête
 * doivent être listés pour l'endpoint. Rien d'autre ne sort du serveur.
 */
final class ArtifactApisCatalog
{
    /** Caractères admis dans une variable de chemin (jamais « / », « % », « ? » ni « # »). */
    private const PATH_VALUE = '/^[\p{L}\p{N} _.,:\'()\-]{1,120}$/u';

    /** Au-delà, la recherche renvoie un index compact plutôt que le détail des endpoints. */
    private const DETAIL_MAX = 6;

    /** Clés d'une source d'API d'artefact (`data.sources.<x>`). */
    public const SOURCE_KEYS = ['api', 'endpoint', 'pathParams', 'params', 'vary', 'key', 'refresh'];

    /** Paramètres réglables par le visiteur (`vary`) dans une source. */
    public const MAX_VARY = 8;

    /** Chemin de DataProvider d'un paramètre de `vary` (ex. `geo.lat`, `choix.ville`). */
    private const DP_PATH = '/^[A-Za-z_$][A-Za-z0-9_$-]{0,63}(\.[A-Za-z0-9_$-]{1,64}){0,7}$/';

    /** @var array<string, mixed> */
    private array $data;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/artifacts/apis-catalog.json')]
        private readonly string $path,
    ) {
        $raw = file_get_contents($this->path);
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        $this->data = \is_array($decoded) ? $decoded : [];
    }

    public function timeoutSeconds(): float
    {
        return (float) ($this->data['limits']['timeoutSeconds'] ?? 8);
    }

    public function maxBytes(): int
    {
        return (int) ($this->data['limits']['maxBytes'] ?? 400000);
    }

    public function cacheSeconds(): int
    {
        return (int) ($this->data['limits']['cacheSeconds'] ?? 300);
    }

    private function maxParamLength(): int
    {
        return (int) ($this->data['limits']['maxParamLength'] ?? 200);
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->apis());
    }

    /**
     * Index (sans filtre) ou détail des APIs qui correspondent à la recherche.
     *
     * @return array<string, mixed>
     */
    public function search(?string $query = null, ?string $category = null): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/', self::fold((string) $query)) ?: []));
        $category = $category !== null && $category !== '' ? $category : null;
        $matches = [];
        foreach ($this->apis() as $id => $api) {
            if ($category !== null && ($api['category'] ?? '') !== $category) {
                continue;
            }
            $haystack = self::fold($id.' '.($api['label'] ?? '').' '.($api['category'] ?? '').' '.$this->endpointText($api));
            foreach ($terms as $term) {
                if (!str_contains($haystack, $term)) {
                    continue 2;
                }
            }
            $matches[$id] = $api;
        }

        $out = ['categories' => $this->data['categories'] ?? new \stdClass(), 'count' => \count($matches)];
        $detailed = ($terms !== [] || $category !== null) && \count($matches) <= self::DETAIL_MAX;
        $out['apis'] = [];
        foreach ($matches as $id => $api) {
            $entry = ['id' => $id, 'label' => $api['label'] ?? $id, 'category' => $api['category'] ?? ''];
            if ($detailed) {
                $entry['doc'] = $api['doc'] ?? null;
                $entry['endpoints'] = $this->describeEndpoints($api);
            } else {
                $entry['endpoints'] = array_keys($api['endpoints'] ?? []);
            }
            $out['apis'][] = $entry;
        }
        if (!$detailed && $matches !== []) {
            $out['hint'] = 'Précise la recherche (query ou category) pour voir les paramètres et un exemple de chaque endpoint.';
        }

        return $out;
    }

    /**
     * URL finale d'un appel, ou exception (message destiné au modèle).
     *
     * @param array<string, mixed> $pathParams
     * @param array<string, mixed> $params
     *
     * @return array{url: string, host: string}
     */
    public function buildUrl(string $apiId, string $endpointId, array $pathParams = [], array $params = []): array
    {
        $api = $this->apis()[$apiId] ?? null;
        if ($api === null) {
            throw new \InvalidArgumentException(sprintf('API inconnue « %s ». Appelle search_public_apis.', $apiId));
        }
        $endpoint = $api['endpoints'][$endpointId] ?? null;
        if (!\is_array($endpoint)) {
            throw new \InvalidArgumentException(sprintf('Endpoint inconnu « %s » pour %s (disponibles : %s).', $endpointId, $apiId, implode(', ', array_keys($api['endpoints'] ?? []))));
        }

        $base = parse_url((string) ($api['baseUrl'] ?? ''));
        if (!\is_array($base) || ($base['scheme'] ?? '') !== 'https' || !isset($base['host']) || isset($base['path']) || isset($base['query'])) {
            throw new \LogicException(sprintf('Catalogue : baseUrl invalide pour %s.', $apiId));
        }

        $path = (string) ($endpoint['path'] ?? '');
        $declared = array_values(array_filter((array) ($endpoint['pathParams'] ?? []), 'is_string'));
        $given = array_keys($pathParams);
        if ($extra = array_diff($given, $declared)) {
            throw new \InvalidArgumentException(sprintf('path_params inconnus : %s (attendus : %s).', implode(', ', $extra), $declared === [] ? 'aucun' : implode(', ', $declared)));
        }
        foreach ($declared as $name) {
            if (!\array_key_exists($name, $pathParams)) {
                throw new \InvalidArgumentException(sprintf('path_params.%s est obligatoire.', $name));
            }
            $value = $this->scalar($pathParams[$name], 'path_params.'.$name);
            if (!preg_match(self::PATH_VALUE, $value) || $value === '.' || $value === '..') {
                throw new \InvalidArgumentException(sprintf('path_params.%s : valeur refusée (lettres, chiffres, espace et _ . , : \' ( ) - seulement).', $name));
            }
            $enum = $endpoint['pathEnums'][$name] ?? null;
            if (\is_array($enum) && !\in_array($value, $enum, true)) {
                throw new \InvalidArgumentException(sprintf('path_params.%s doit valoir : %s.', $name, implode(', ', $enum)));
            }
            $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
        }
        if (str_contains($path, '{')) {
            throw new \LogicException(sprintf('Catalogue : variable de chemin non déclarée pour %s/%s.', $apiId, $endpointId));
        }

        $allowed = array_values(array_filter((array) ($endpoint['params'] ?? []), 'is_string'));
        if ($extra = array_diff(array_keys($params), $allowed)) {
            throw new \InvalidArgumentException(sprintf('params inconnus : %s (autorisés : %s).', implode(', ', $extra), $allowed === [] ? 'aucun' : implode(', ', $allowed)));
        }
        foreach ((array) ($endpoint['required'] ?? []) as $name) {
            if (!\array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
                throw new \InvalidArgumentException(sprintf('params.%s est obligatoire.', $name));
            }
        }
        $query = [];
        foreach ($params as $name => $value) {
            $query[(string) $name] = $this->scalar($value, 'params.'.$name);
        }

        $url = 'https://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '').$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        return ['url' => $url, 'host' => $base['host']];
    }

    /**
     * Erreurs d'une source d'API d'artefact (`data.sources.<x>` avec `api`) :
     * `{api, endpoint, pathParams?, params?, vary?: {param: "dp.chemin"}, key?, refresh?}`.
     * Les valeurs fixes sont vérifiées comme celles de l'agent ; un paramètre obligatoire peut venir de `vary`.
     *
     * @param array<string, mixed> $src
     *
     * @return list<string>
     */
    public function validateSource(array $src): array
    {
        $apiId = $src['api'] ?? null;
        $endpointId = $src['endpoint'] ?? null;
        if (!\is_string($apiId) || !isset($this->apis()[$apiId])) {
            return [sprintf('api inconnue (catalogue : %s).', implode(', ', $this->ids()))];
        }
        $endpoint = \is_string($endpointId) ? ($this->apis()[$apiId]['endpoints'][$endpointId] ?? null) : null;
        if (!\is_array($endpoint)) {
            return [sprintf('endpoint inconnu pour %s (disponibles : %s).', $apiId, implode(', ', array_keys($this->apis()[$apiId]['endpoints'] ?? [])))];
        }

        $errors = [];
        foreach (array_keys($src) as $key) {
            if (!\in_array($key, self::SOURCE_KEYS, true)) {
                $errors[] = sprintf('clé « %s » non autorisée dans une source d’API (%s).', $key, implode(', ', self::SOURCE_KEYS));
            }
        }
        $pathNames = array_values(array_filter((array) ($endpoint['pathParams'] ?? []), 'is_string'));
        $paramNames = array_values(array_filter((array) ($endpoint['params'] ?? []), 'is_string'));
        foreach (['pathParams', 'params'] as $section) {
            if (isset($src[$section]) && (!\is_array($src[$section]) || array_is_list($src[$section]) && $src[$section] !== [])) {
                $errors[] = $section.' doit être un objet.';
            }
        }
        $vary = $src['vary'] ?? [];
        if (!\is_array($vary) || (array_is_list($vary) && $vary !== [])) {
            $errors[] = 'vary doit être un objet {paramètre: "dp.chemin"}.';
            $vary = [];
        }
        if (\count($vary) > self::MAX_VARY) {
            $errors[] = sprintf('vary : %d paramètres au plus.', self::MAX_VARY);
        }
        foreach ($vary as $name => $dpPath) {
            if (!\in_array((string) $name, [...$pathNames, ...$paramNames], true)) {
                $errors[] = sprintf('vary.%s : paramètre inconnu de %s/%s.', $name, $apiId, $endpointId);
            }
            if (!\is_string($dpPath) || !preg_match(self::DP_PATH, $dpPath)) {
                $errors[] = sprintf('vary.%s : chemin de DataProvider attendu (ex. "geo.lat").', $name);
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        // Valeurs fixes vérifiées par buildUrl ; un paramètre de vary absent des valeurs fixes reçoit une valeur
        // d'essai (« 0 » passe toutes les règles), le visiteur fournira la vraie.
        $pathParams = \is_array($src['pathParams'] ?? null) ? $src['pathParams'] : [];
        $params = \is_array($src['params'] ?? null) ? $src['params'] : [];
        foreach (array_keys($vary) as $name) {
            $name = (string) $name;
            if (\in_array($name, $pathNames, true)) {
                $pathParams[$name] ??= '0';
            } else {
                $params[$name] ??= '0';
            }
        }
        try {
            $this->buildUrl($apiId, $endpointId, $pathParams, $params);
        } catch (\InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }

        return $errors;
    }

    /**
     * URL d'une source d'API déclarée (déjà validée), avec les valeurs du visiteur pour les seuls paramètres
     * listés dans `vary` (les autres sont ignorés ; une valeur vide garde la valeur fixe du document).
     *
     * @param array<string, mixed> $src
     * @param array<string, mixed> $visitor
     *
     * @return array{url: string, host: string}
     */
    public function buildSourceUrl(array $src, array $visitor): array
    {
        $apiId = (string) ($src['api'] ?? '');
        $endpointId = (string) ($src['endpoint'] ?? '');
        $endpoint = $this->apis()[$apiId]['endpoints'][$endpointId] ?? null;
        if (!\is_array($endpoint)) {
            throw new \InvalidArgumentException('Source d’API inconnue.');
        }
        $pathNames = array_values(array_filter((array) ($endpoint['pathParams'] ?? []), 'is_string'));
        $pathParams = \is_array($src['pathParams'] ?? null) ? $src['pathParams'] : [];
        $params = \is_array($src['params'] ?? null) ? $src['params'] : [];
        $vary = \is_array($src['vary'] ?? null) ? $src['vary'] : [];
        foreach (array_keys($vary) as $name) {
            $name = (string) $name;
            $value = $visitor[$name] ?? null;
            if ($value === null || $value === '' || \is_array($value)) {
                continue;
            }
            if (\in_array($name, $pathNames, true)) {
                $pathParams[$name] = $value;
            } else {
                $params[$name] = $value;
            }
        }

        return $this->buildUrl($apiId, $endpointId, $pathParams, $params);
    }

    /** @return array<string, array<string, mixed>> */
    private function apis(): array
    {
        $apis = $this->data['apis'] ?? [];

        return \is_array($apis) ? array_filter($apis, 'is_array') : [];
    }

    /** @param array<string, mixed> $api */
    private function endpointText(array $api): string
    {
        $text = [];
        foreach ($api['endpoints'] ?? [] as $id => $endpoint) {
            $text[] = $id.' '.($endpoint['description'] ?? '');
        }

        return implode(' ', $text);
    }

    /**
     * @param array<string, mixed> $api
     *
     * @return list<array<string, mixed>>
     */
    private function describeEndpoints(array $api): array
    {
        $out = [];
        foreach ($api['endpoints'] ?? [] as $id => $endpoint) {
            $entry = ['id' => $id, 'description' => $endpoint['description'] ?? ''];
            foreach (['pathParams', 'params', 'required', 'pathEnums'] as $key) {
                if (!empty($endpoint[$key])) {
                    $entry[$key] = $endpoint[$key];
                }
            }
            if (isset($endpoint['example'])) {
                $entry['example'] = $endpoint['example'];
            }
            $out[] = $entry;
        }

        return $out;
    }

    private function scalar(mixed $value, string $label): string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new \InvalidArgumentException(sprintf('%s : une valeur simple est attendue.', $label));
        }
        $value = (string) $value;
        if (mb_strlen($value) > $this->maxParamLength() || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException(sprintf('%s : valeur trop longue ou avec des caractères de contrôle.', $label));
        }

        return $value;
    }

    private static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'œ' => 'oe',
        ]);
    }
}
