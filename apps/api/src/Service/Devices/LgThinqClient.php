<?php

declare(strict_types=1);

namespace App\Service\Devices;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client de l'API officielle LG ThinQ Connect (jeton d'accès personnel, https://connect-pat.lgthinq.com).
 *
 * Hôte fixe `api-{kic|aic|eic}.lgthinq.com` choisi par le pays, trois appels seulement : liste des appareils,
 * état d'un appareil, commande (`POST devices/{id}/control`, corps `{ressource: {propriété: valeur}}`, ex.
 * `{"operation": {"airConOperationMode": "POWER_ON"}}`). Les valeurs permises sont vérifiées par LG d'après le
 * profil de l'appareil ; ici, seulement la forme (objets courts de valeurs simples). Pas de réseau privé,
 * délai et taille bornés, pas de redirection hors de l'hôte.
 */
class LgThinqClient
{
    /** Clé publique de l'API ThinQ Connect (la même pour tous les clients, publiée dans le SDK officiel de LG). */
    public const API_KEY = 'v6GFvkweNo7DK7yD3ylIZ9w52aKBU0eJ7wLXkSR3';
    public const DEVICE_ID = '/^[A-Za-z0-9_.-]{1,128}$/';
    private const PROPERTY = '/^[A-Za-z][A-Za-z0-9]{0,63}$/';
    private const MAX_BYTES = 262144;
    private const TIMEOUT = 10;

    /** Pays servis par la région Asie-Pacifique (`kic`) et Amériques (`aic`) ; les autres par l'Europe (`eic`). */
    private const KIC = ['AU', 'BD', 'CN', 'HK', 'ID', 'IN', 'JP', 'KH', 'KR', 'LA', 'LK', 'MM', 'MY', 'NP', 'NZ', 'PH', 'SG', 'TH', 'TW', 'VN'];
    private const AIC = ['AG', 'AR', 'AW', 'BB', 'BO', 'BR', 'BS', 'BZ', 'CA', 'CL', 'CO', 'CR', 'CU', 'DM', 'DO', 'EC', 'GD', 'GT', 'GY', 'HN', 'HT', 'JM', 'KN', 'LC', 'MX', 'NI', 'PA', 'PE', 'PR', 'PY', 'SR', 'SV', 'TT', 'US', 'UY', 'VC', 'VE'];

    public function __construct(
        private readonly HttpClientInterface $http,
        /** Toujours vrai en service ; faux seulement dans les tests (client simulé, pas de DNS à résoudre). */
        private readonly bool $blockPrivateNetwork = true,
    ) {
    }

    public static function host(string $country): string
    {
        $country = strtoupper($country);
        $region = \in_array($country, self::KIC, true) ? 'kic' : (\in_array($country, self::AIC, true) ? 'aic' : 'eic');

        return sprintf('api-%s.lgthinq.com', $region);
    }

    /**
     * Appareils du compte, réduits à `{id, type, model, alias}`.
     *
     * @return list<array{id: string, type: string, model: string, alias: string}>
     */
    public function devices(LgThinqCredentials $c): array
    {
        $list = $this->request($c, 'GET', 'devices');
        $out = [];
        foreach (\is_array($list) ? $list : [] as $d) {
            if (!\is_array($d) || !\is_string($d['deviceId'] ?? null)) {
                continue;
            }
            $info = \is_array($d['deviceInfo'] ?? null) ? $d['deviceInfo'] : [];
            $out[] = [
                'id' => $d['deviceId'],
                'type' => (string) ($info['deviceType'] ?? ''),
                'model' => (string) ($info['modelName'] ?? ''),
                'alias' => (string) ($info['alias'] ?? ''),
            ];
        }

        return $out;
    }

    /** État courant d'un appareil, tel que LG le renvoie (`{operation: {...}, temperature: {...}, ...}`). */
    public function state(LgThinqCredentials $c, string $deviceId): mixed
    {
        return $this->request($c, 'GET', 'devices/'.self::checkDeviceId($deviceId).'/state');
    }

    /**
     * Commande : `{ressource: {propriété: valeur}}`.
     *
     * @param array<string, mixed> $command
     */
    public function control(LgThinqCredentials $c, string $deviceId, array $command): mixed
    {
        return $this->request($c, 'POST', 'devices/'.self::checkDeviceId($deviceId).'/control', self::checkCommand($command), ['x-conditional-control' => 'true']);
    }

    public static function checkDeviceId(string $deviceId): string
    {
        if (!preg_match(self::DEVICE_ID, $deviceId)) {
            throw new DeviceException('Identifiant d’appareil invalide.', 400);
        }

        return $deviceId;
    }

    /**
     * Forme d'une commande : 1 à 4 ressources, chacune 1 à 6 propriétés de valeur simple
     * (texte de 64 caractères au plus, nombre, booléen).
     *
     * @param array<mixed> $command
     *
     * @return array<string, array<string, string|int|float|bool>>
     */
    public static function checkCommand(array $command): array
    {
        if ($command === [] || array_is_list($command) || \count($command) > 4) {
            throw new DeviceException('Commande invalide : {ressource: {propriété: valeur}} attendu (4 ressources au plus).', 400);
        }
        $out = [];
        foreach ($command as $resource => $props) {
            if (!\is_string($resource) || !preg_match(self::PROPERTY, $resource) || !\is_array($props) || $props === [] || array_is_list($props) || \count($props) > 6) {
                throw new DeviceException('Commande invalide : chaque ressource est un objet de 1 à 6 propriétés.', 400);
            }
            foreach ($props as $key => $value) {
                $ok = \is_string($key) && preg_match(self::PROPERTY, $key)
                    && ((\is_string($value) && $value !== '' && mb_strlen($value) <= 64) || \is_bool($value) || \is_int($value) || (\is_float($value) && is_finite($value)));
                if (!$ok) {
                    throw new DeviceException(sprintf('Commande invalide : propriété « %s.%s ».', $resource, \is_string($key) ? $key : '?'), 400);
                }
                $out[$resource][$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     */
    private function request(LgThinqCredentials $c, string $method, string $path, ?array $json = null, array $headers = []): mixed
    {
        $host = self::host($c->country);
        $client = $this->blockPrivateNetwork ? new NoPrivateNetworkHttpClient($this->http) : $this->http;
        $options = [
            'timeout' => self::TIMEOUT,
            'max_duration' => self::TIMEOUT * 2,
            'max_redirects' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$c->token,
                'x-country' => strtoupper($c->country),
                'x-message-id' => rtrim(strtr(base64_encode(Uuid::v4()->toBinary()), '+/', '-_'), '='),
                'x-client-id' => $c->clientId,
                'x-api-key' => self::API_KEY,
                'x-service-phase' => 'OP',
                ...$headers,
            ],
            'on_progress' => static function (int $downloaded): void {
                if ($downloaded > self::MAX_BYTES) {
                    throw new \RuntimeException('Réponse trop volumineuse.');
                }
            },
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $client->request($method, sprintf('https://%s/%s', $host, $path), $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (HttpClientException|\RuntimeException $e) {
            throw new DeviceException('LG ThinQ ne répond pas : '.$e->getMessage(), 502, $e);
        }
        try {
            $payload = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $payload = null;
        }
        if ($status >= 400 || !\is_array($payload)) {
            throw self::error($status, \is_array($payload) ? $payload : []);
        }

        return $payload['response'] ?? null;
    }

    /** @param array<mixed> $payload */
    private static function error(int $status, array $payload): DeviceException
    {
        $err = \is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $code = (string) ($err['code'] ?? '');
        $message = mb_substr((string) ($err['message'] ?? ''), 0, 200);
        // Le message de LG (et son code) est conservé : appareil hors ligne, valeur refusée par le profil…
        $text = match (true) {
            $status === 401 => 'Jeton LG ThinQ refusé : recrée-le sur connect-pat.lgthinq.com puis enregistre-le dans Tadaaa.',
            $status === 404 => 'Appareil introuvable sur ce compte LG ThinQ.',
            $status === 429 => 'LG ThinQ limite les appels : réessaie dans un instant.',
            $message !== '' => sprintf('LG ThinQ : %s%s', $message, $code !== '' ? ' ('.$code.')' : ''),
            default => sprintf('LG ThinQ a répondu %d.', $status),
        };
        $http = match (true) {
            // 403 et non 401 : un 401 voudrait dire « visiteur non connecté à Tadaaa ».
            $status === 401 => 403,
            $status === 404 => 404,
            $status === 429 => 429,
            $status >= 400 && $status < 500 => 422,
            default => 502,
        };

        return new DeviceException($text, $http);
    }
}
