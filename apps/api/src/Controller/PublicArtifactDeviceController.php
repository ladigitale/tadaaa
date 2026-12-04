<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Devices\ArtifactDeviceService;
use App\Service\Devices\DeviceException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Appareils connectés d'un artefact publié (`data.devices.<nom>`), toujours ceux du visiteur connecté :
 *   GET  /{slug}/devices/{nom}?device=…&k=…    {devices, device, state}
 *   POST /{slug}/devices/{nom}/control?k=…     {"device": "…", "command": {ressource: {propriété: valeur}}}
 * Erreurs : `{error, code}` avec `code` = login (anonyme), unlinked (pas de jeton), token (jeton refusé par LG), device (refus de l'appareil).
 */
#[Route('/api/public/artifacts/{slug}/devices/{name}', requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[A-Za-z_$][A-Za-z0-9_$-]{0,63}'])]
final class PublicArtifactDeviceController extends AbstractController
{
    public function __construct(
        private readonly ArtifactDeviceService $devices,
        #[Autowire(service: 'limiter.artifacts_devices')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('', name: 'api_public_artifact_device_read', methods: ['GET'])]
    public function read(string $slug, string $name, Request $request): JsonResponse
    {
        return $this->guard($request, fn (?User $user) => $this->devices->read(
            $slug,
            $request->query->getString('k') ?: null,
            $user,
            $name,
            $request->query->getString('device') ?: null,
        ));
    }

    #[Route('/control', name: 'api_public_artifact_device_control', methods: ['POST'])]
    public function control(string $slug, string $name, Request $request): JsonResponse
    {
        return $this->guard($request, function (?User $user) use ($slug, $name, $request): array {
            if (\strlen($request->getContent()) > 4096) {
                throw new DeviceException('Commande trop volumineuse.', 413);
            }
            try {
                $body = $request->toArray();
            } catch (\Throwable) {
                throw new DeviceException('JSON invalide.', 400);
            }
            $device = $body['device'] ?? null;
            $command = $body['command'] ?? null;
            if (!\is_array($command)) {
                throw new DeviceException('Commande manquante : {"command": {ressource: {propriété: valeur}}}.', 400);
            }

            return $this->devices->control($slug, $request->query->getString('k') ?: null, $user, $name, \is_string($device) ? $device : null, $command);
        });
    }

    /** @param callable(?User): array<string, mixed> $fn */
    private function guard(Request $request, callable $fn): JsonResponse
    {
        $user = $this->getUser();
        $user = $user instanceof User ? $user : null;
        $limit = $this->limiter->create($user?->getUserIdentifier() ?? ($request->getClientIp() ?: 'anon'))->consume(1);
        if (!$limit->isAccepted()) {
            return $this->noStore($this->json(['error' => 'Trop de requêtes, réessaie dans un instant.', 'code' => 'rate'], 429));
        }
        try {
            return $this->noStore($this->json($fn($user), 200, [], ['preserve_empty_objects' => true]));
        } catch (DeviceException $e) {
            $code = match ($e->getHttpStatus()) {
                401 => 'login',
                409 => 'unlinked',
                403 => 'token',
                default => 'device',
            };

            return $this->noStore($this->json(['error' => $e->getMessage(), 'code' => $code], $e->getHttpStatus()));
        }
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        // Réponse propre au visiteur connecté : jamais en cache partagé.
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
