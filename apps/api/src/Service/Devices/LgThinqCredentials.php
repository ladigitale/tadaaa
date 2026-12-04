<?php

declare(strict_types=1);

namespace App\Service\Devices;

/** Jeton déchiffré et réglages d'un compte LG ThinQ, le temps d'un appel (jamais sérialisé). */
final class LgThinqCredentials implements \JsonSerializable
{
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $token,
        public readonly string $country,
        public readonly string $clientId,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['country' => $this->country, 'clientId' => $this->clientId];
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
