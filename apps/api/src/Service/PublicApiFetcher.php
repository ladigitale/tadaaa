<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * GET sur une URL construite par {@see ArtifactApisCatalog::buildUrl()} (jamais une URL libre), partagé par
 * l'agent de l'atelier (`fetch_public_api`) et les sources d'API des artefacts publiés (`data.sources.<x>.api`).
 *
 * Défenses : GET seul, aucun en-tête d'identification, redirection hors de l'hôte du catalogue refusée,
 * pas de réseau privé (NoPrivateNetworkHttpClient), délai et taille bornés par le catalogue. Réponse mise en
 * cache par URL ({@see ArtifactApisCatalog::cacheSeconds()}) : mille visiteurs d'une même page font un appel.
 */
final class PublicApiFetcher
{
    public function __construct(
        private readonly ArtifactApisCatalog $catalog,
        private readonly HttpClientInterface $http,
        private readonly CacheInterface $cache,
        /** Toujours vrai en service ; faux seulement dans les tests (client simulé, pas de DNS à résoudre). */
        private readonly bool $blockPrivateNetwork = true,
    ) {
    }

    /**
     * @return array{status: int, body: string}
     *
     * @throws \Symfony\Contracts\HttpClient\Exception\ExceptionInterface|\RuntimeException appel impossible
     */
    public function get(string $url, string $host): array
    {
        /** @var array{status: int, body: string} $res */
        $res = $this->cache->get('public_api_'.sha1($url), function (ItemInterface $item) use ($url, $host): array {
            $res = $this->request($url, $host);
            // Une erreur de l'API n'occupe pas le cache aussi longtemps qu'une réponse valable.
            $item->expiresAfter($res['status'] >= 400 ? min(30, $this->catalog->cacheSeconds()) : $this->catalog->cacheSeconds());

            return $res;
        });

        return $res;
    }

    /** @return array{status: int, body: string} */
    private function request(string $url, string $host): array
    {
        $max = $this->catalog->maxBytes();
        $client = $this->blockPrivateNetwork ? new NoPrivateNetworkHttpClient($this->http) : $this->http;
        $response = $client->request('GET', $url, [
            'timeout' => $this->catalog->timeoutSeconds(),
            'max_duration' => $this->catalog->timeoutSeconds() * 2,
            'max_redirects' => 3,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'Tadaaa-Artefacts/1.0 (+https://tadaaa.space)',
            ],
            // Coupe avant le corps : trop gros, ou redirigé vers un autre hôte que celui du catalogue.
            'on_progress' => static function (int $downloaded, int $total, array $info) use ($max, $host): void {
                $current = parse_url((string) ($info['url'] ?? ''), \PHP_URL_HOST);
                if (\is_string($current) && strcasecmp($current, $host) !== 0) {
                    throw new \RuntimeException('Redirection vers un autre hôte refusée.');
                }
                if ($downloaded > $max) {
                    throw new \RuntimeException(sprintf('Réponse trop volumineuse (plus de %d Ko) : réduis avec limit / fields.', intdiv($max, 1000)));
                }
            },
        ]);

        return ['status' => $response->getStatusCode(), 'body' => $response->getContent(false)];
    }
}
