<?php

declare(strict_types=1);

namespace App\Service\Devices;

use App\Entity\ArtifactVisibility;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use App\Service\DatasetAccessService;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Appareils connectés d'un artefact publié : `data.devices.<nom> = {provider: "lg-thinq", type?, device?, refresh?}`.
 *
 * L'artefact est une télécommande générique : chaque visiteur connecté pilote SES appareils, avec le jeton qu'il a
 * lui-même enregistré dans Tadaaa ({@see DeviceAccountService}). Ni l'auteur de la page ni un autre visiteur ne
 * passent par le compte de quelqu'un d'autre ; un visiteur anonyme ne reçoit rien. La déclaration est relue dans
 * la version en ligne du document (mêmes droits de lecture que l'artefact : public, lien `k`, membre).
 */
class ArtifactDeviceService
{
    /** Liste des appareils gardée par utilisateur (l'état, lui, est relu à chaque fois). */
    private const DEVICES_CACHE_SECONDS = 300;

    public function __construct(
        private readonly ArtifactRepository $artifacts,
        private readonly ArtifactVersionRepository $versions,
        private readonly DatasetAccessService $access,
        private readonly DeviceAccountService $accounts,
        private readonly LgThinqClient $lg,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * `{devices: [{id, type, model, alias}], device: id|null, state: {...}|null}` pour le visiteur connecté.
     *
     * @throws DeviceException
     */
    public function read(string $slug, ?string $linkToken, ?User $user, string $name, ?string $deviceId): array
    {
        $decl = $this->declared($slug, $linkToken, $user, $name);
        $c = $this->credentials($user);
        $devices = $this->devices($user, $c);
        $device = $this->pick($devices, $deviceId, $decl['type'] ?? null);

        return [
            'devices' => $devices,
            'device' => $device,
            'state' => $device !== null ? $this->lg->state($c, $device) : null,
        ];
    }

    /**
     * Commande `{ressource: {propriété: valeur}}` envoyée à un appareil du visiteur connecté.
     *
     * @param array<mixed> $command
     *
     * @throws DeviceException
     */
    public function control(string $slug, ?string $linkToken, ?User $user, string $name, ?string $deviceId, array $command): array
    {
        $decl = $this->declared($slug, $linkToken, $user, $name);
        $command = LgThinqClient::checkCommand($command);
        $c = $this->credentials($user);
        $devices = $this->devices($user, $c);
        $device = $this->pick($devices, $deviceId, $decl['type'] ?? null);
        if ($device === null || ($deviceId !== null && $deviceId !== '' && $device !== $deviceId)) {
            throw new DeviceException('Appareil introuvable sur ton compte LG ThinQ.', 404);
        }
        $this->lg->control($c, $device, $command);

        return ['ok' => true, 'device' => $device];
    }

    /** @return array<string, mixed> */
    private function declared(string $slug, ?string $linkToken, ?User $user, string $name): array
    {
        $artifact = $this->artifacts->findOneBySlug($slug);
        if ($artifact === null) {
            throw new DeviceException('Artefact introuvable.', 404);
        }
        $vis = $artifact->getVisibility();
        $open = $vis === ArtifactVisibility::Public
            || ($vis === ArtifactVisibility::Link && $artifact->getLinkToken() !== null && $linkToken !== null && hash_equals($artifact->getLinkToken(), $linkToken))
            || ($user !== null && $this->access->getRole($user, $artifact->getDataset()) !== null);
        if (!$open) {
            throw new DeviceException('Artefact introuvable.', 404);
        }
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getLiveVersion());
        $decl = $version?->getDocument()['data']['devices'][$name] ?? null;
        if (!\is_array($decl) || ($decl['provider'] ?? null) !== DeviceAccountService::LG_THINQ) {
            throw new DeviceException('Appareil introuvable dans ce document.', 404);
        }

        return $decl;
    }

    private function credentials(?User $user): LgThinqCredentials
    {
        if ($user === null) {
            throw new DeviceException('Connecte-toi à Tadaaa pour piloter tes appareils.', 401);
        }
        $c = $this->accounts->lgThinq($user);
        if ($c === null) {
            throw new DeviceException('Aucun compte LG ThinQ lié : ajoute ton jeton dans Tadaaa (Réglages → Appareils connectés).', 409);
        }

        return $c;
    }

    /** @return list<array{id: string, type: string, model: string, alias: string}> */
    private function devices(User $user, LgThinqCredentials $c): array
    {
        // Clé liée au jeton (empreinte) : un nouveau jeton relit la liste aussitôt.
        $key = sprintf('lg_thinq_devices_%s_%s', $user->getId()->toRfc4122(), substr(hash('sha256', $c->token.'|'.$c->country), 0, 16));

        return $this->cache->get($key, function (ItemInterface $item) use ($c): array {
            $item->expiresAfter(self::DEVICES_CACHE_SECONDS);

            return $this->lg->devices($c);
        });
    }

    /** @param list<array{id: string, type: string, model: string, alias: string}> $devices */
    private function pick(array $devices, ?string $deviceId, mixed $type): ?string
    {
        if ($deviceId !== null && $deviceId !== '') {
            foreach ($devices as $d) {
                if ($d['id'] === $deviceId) {
                    return $d['id'];
                }
            }

            return null;
        }
        foreach ($devices as $d) {
            if (!\is_string($type) || $type === '' || $d['type'] === $type) {
                return $d['id'];
            }
        }

        return null;
    }
}
