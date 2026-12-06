<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ArtifactMessageService;
use App\Service\ArtifactStatsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Statistiques d'usage et messages des visiteurs d'un artefact, pour les membres qui peuvent le modifier :
 *   GET    /{id}/stats?days=30                     agrégats de la période (1…365 jours)
 *   GET    /{id}/messages?unread=1&limit=&offset=  messages, récents d'abord
 *   PATCH  /{id}/messages/{messageId}              {"read": true | false}
 *   DELETE /{id}/messages/{messageId}
 * `id` : identifiant ou slug, comme les autres routes d'artefacts.
 */
#[Route('/api/artifacts')]
#[IsGranted('ROLE_USER')]
final class ArtifactStatsController extends AbstractController
{
    public function __construct(
        private readonly ArtifactStatsService $stats,
        private readonly ArtifactMessageService $messages,
    ) {
    }

    #[Route('/{id}/stats', name: 'api_artifacts_stats', methods: ['GET'])]
    public function stats(string $id, Request $request): JsonResponse
    {
        $days = $request->query->has('days') ? $request->query->getInt('days') : 30;

        return $this->private($this->json($this->stats->readForUser($this->user(), $id, $days)));
    }

    #[Route('/{id}/messages', name: 'api_artifacts_messages_list', methods: ['GET'])]
    public function list(string $id, Request $request): JsonResponse
    {
        return $this->private($this->json($this->messages->listForUser(
            $this->user(),
            $id,
            $request->query->getBoolean('unread'),
            $request->query->has('limit') ? $request->query->getInt('limit') : 50,
            $request->query->getInt('offset'),
        )));
    }

    #[Route('/{id}/messages/{messageId}', name: 'api_artifacts_messages_patch', methods: ['PATCH'])]
    public function patch(string $id, string $messageId, Request $request): JsonResponse
    {
        /** @var mixed $body */
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_bool($body['read'] ?? null)) {
            throw new BadRequestHttpException('Corps attendu : {"read": true | false}.');
        }

        return $this->private($this->json($this->messages->setRead($this->user(), $id, $messageId, $body['read'])));
    }

    #[Route('/{id}/messages/{messageId}', name: 'api_artifacts_messages_delete', methods: ['DELETE'])]
    public function delete(string $id, string $messageId): Response
    {
        $this->messages->delete($this->user(), $id, $messageId);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }

    private function private(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
