<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\User;
use App\Service\AuditLogger;
use App\Service\Devices\DeviceAccountService;
use App\Service\Devices\DeviceException;
use App\Service\Devices\LgThinqClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Appareils connectés de l'utilisateur connecté (Réglages) :
 *   GET    /api/devices/{fournisseur}        état de la liaison (jamais le jeton)
 *   PUT    /api/devices/{fournisseur}        {token?, country?}
 *   DELETE /api/devices/{fournisseur}        délier
 *   POST   /api/devices/{fournisseur}/test   liste des appareils vus avec le jeton enregistré
 */
#[Route('/api/devices/{provider}', requirements: ['provider' => '[a-z0-9-]{2,32}'])]
#[IsGranted('ROLE_USER')]
final class DeviceAccountController extends AbstractController
{
    public function __construct(
        private readonly DeviceAccountService $accounts,
        private readonly LgThinqClient $lg,
        private readonly AuditLogger $audit,
        #[Autowire(service: 'limiter.devices_test')]
        private readonly RateLimiterFactoryInterface $testLimiter,
    ) {
    }

    #[Route('', name: 'api_devices_get', methods: ['GET'])]
    public function show(string $provider): JsonResponse
    {
        return $this->guard(fn () => $this->json($this->accounts->view($this->user(), $provider)));
    }

    #[Route('', name: 'api_devices_put', methods: ['PUT'])]
    public function update(string $provider, Request $request): JsonResponse
    {
        return $this->guard(function () use ($provider, $request): JsonResponse {
            $user = $this->user();
            try {
                $patch = $request->toArray();
            } catch (\Throwable) {
                return $this->json(['detail' => 'JSON invalide.'], 400);
            }
            $errors = $this->accounts->update($user, $provider, $patch);
            if ($errors !== []) {
                return $this->json(['detail' => $errors[0]['message'], 'violations' => $errors], 422);
            }
            $this->log($user, 'devices.account_updated', ['provider' => $provider, 'tokenChanged' => \array_key_exists('token', $patch)], $request);

            return $this->json($this->accounts->view($user, $provider));
        });
    }

    #[Route('', name: 'api_devices_delete', methods: ['DELETE'])]
    public function unlink(string $provider, Request $request): JsonResponse
    {
        return $this->guard(function () use ($provider, $request): JsonResponse {
            $user = $this->user();
            if ($this->accounts->unlink($user, $provider)) {
                $this->log($user, 'devices.account_unlinked', ['provider' => $provider], $request);
            }

            return $this->json($this->accounts->view($user, $provider));
        });
    }

    #[Route('/test', name: 'api_devices_test', methods: ['POST'])]
    public function test(string $provider): JsonResponse
    {
        return $this->guard(function () use ($provider): JsonResponse {
            $user = $this->user();
            DeviceAccountService::checkProvider($provider);
            if (!$this->testLimiter->create($user->getUserIdentifier())->consume()->isAccepted()) {
                return $this->json(['ok' => false, 'message' => 'Trop d’essais : réessaie dans quelques minutes.'], 429);
            }
            $c = $this->accounts->lgThinq($user);
            if ($c === null) {
                return $this->json(['ok' => false, 'message' => 'Aucun jeton enregistré.']);
            }
            try {
                $devices = $this->lg->devices($c);
            } catch (DeviceException $e) {
                return $this->json(['ok' => false, 'message' => $e->getMessage()]);
            }

            return $this->json([
                'ok' => true,
                'message' => \count($devices) === 0 ? 'Jeton accepté, mais aucun appareil sur ce compte.' : sprintf('Jeton accepté : %d appareil(s).', \count($devices)),
                'devices' => $devices,
            ]);
        });
    }

    /** @param callable(): JsonResponse $fn */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (DeviceException $e) {
            return $this->json(['detail' => $e->getMessage()], $e->getHttpStatus());
        }
    }

    /** @param array<string, mixed> $meta */
    private function log(User $user, string $action, array $meta, Request $request): void
    {
        try {
            $this->audit->log($user, AuditLog::CATEGORY_TOKEN, $action, $meta, $request->getClientIp());
        } catch (\Throwable) {
            // L'observabilité ne doit pas bloquer l'enregistrement.
        }
    }

    private function user(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
