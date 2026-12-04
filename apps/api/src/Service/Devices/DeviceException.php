<?php

declare(strict_types=1);

namespace App\Service\Devices;

/** Erreur d'un appel d'appareil connecté : message lisible par le visiteur et statut HTTP à renvoyer. */
final class DeviceException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $httpStatus = 502, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
