<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ArtifactMessageService;
use App\Service\ArtifactStatsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Statistiques d'usage et messages des visiteurs, envoyés par le viewer pour tout artefact publié :
 *   POST /{slug}/stats      {"kind": "open" | "time" | "track", …} → 204 (comptage anonyme agrégé par jour)
 *   POST /{slug}/messages   {"text": "…", "contact": "…"}         → 201 {"ok": true} (si data.messages.enabled)
 * Mêmes droits de lecture que le document (public, lien `?k=`, membre). Ni cookie, ni IP, ni identifiant
 * stockés : l'IP ne sert qu'aux limites de débit (en mémoire, par artefact).
 */
#[Route('/api/public/artifacts')]
final class PublicArtifactStatsController extends AbstractController
{
    private const SLUG = '[a-z0-9][a-z0-9-]{2,63}';
    private const MAX_STATS_BYTES = 2048;
    private const MAX_MESSAGE_BYTES = 8192;

    public function __construct(
        private readonly ArtifactStatsService $stats,
        private readonly ArtifactMessageService $messages,
        #[Autowire(service: 'limiter.artifacts_stats')]
        private readonly RateLimiterFactoryInterface $statsLimiter,
        #[Autowire(service: 'limiter.artifacts_messages')]
        private readonly RateLimiterFactoryInterface $messagesLimiter,
    ) {
    }

    /**
     * Le viewer envoie le JSON en `text/plain` avec `keepalive` (pas de requête préliminaire CORS à la
     * fermeture de la page) : le corps brut est décodé quel que soit le Content-Type.
     */
    #[Route('/{slug}/stats', name: 'api_public_artifact_stats', methods: ['POST'], requirements: ['slug' => self::SLUG])]
    public function stats(string $slug, Request $request): Response
    {
        $this->consume($this->statsLimiter, $request, $slug, 'Trop de statistiques, réessayez dans un instant.');
        // Aperçu d'un brouillon : rien n'est compté.
        if ($request->query->getBoolean('draft')) {
            return $this->noContent();
        }
        $raw = $request->getContent();
        if (\strlen($raw) > self::MAX_STATS_BYTES) {
            throw new BadRequestHttpException('Corps trop volumineux.');
        }
        $this->stats->record($slug, $this->link($request), $this->user(), json_decode($raw, true));

        return $this->noContent();
    }

    #[Route('/{slug}/messages', name: 'api_public_artifact_messages', methods: ['POST'], requirements: ['slug' => self::SLUG])]
    public function message(string $slug, Request $request): JsonResponse
    {
        $this->consume($this->messagesLimiter, $request, $slug, 'Trop de messages, réessayez dans quelques minutes.');
        $raw = $request->getContent();
        if (\strlen($raw) > self::MAX_MESSAGE_BYTES) {
            throw new BadRequestHttpException('Message trop long.');
        }
        $response = $this->json($this->messages->post($slug, $this->link($request), $this->user(), json_decode($raw, true)), Response::HTTP_CREATED);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/{slug}/stats', name: 'api_public_artifact_stats_options', methods: ['OPTIONS'], requirements: ['slug' => self::SLUG])]
    #[Route('/{slug}/messages', name: 'api_public_artifact_messages_options', methods: ['OPTIONS'], requirements: ['slug' => self::SLUG])]
    public function options(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function noContent(): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function user(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }

    private function link(Request $request): ?string
    {
        return $request->query->getString('k') ?: null;
    }

    /** Limite par IP et par artefact (clé en mémoire du limiteur, jamais stockée avec les comptages). */
    private function consume(RateLimiterFactoryInterface $factory, Request $request, string $slug, string $message): void
    {
        $limit = $factory->create(($request->getClientIp() ?: 'anon').'|'.$slug)->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), $message);
        }
    }
}
