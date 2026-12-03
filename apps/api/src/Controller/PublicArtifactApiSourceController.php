<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ArtifactApiSourceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Source d'API d'un artefact publié (`data.sources.<nom>.api`) :
 *   GET /{slug}/sources/{nom}?p[param]=valeur&k=…   réponse JSON de l'API du catalogue
 * `p` ne porte que les paramètres listés dans `vary` de la source (les autres sont ignorés).
 */
#[Route('/api/public/artifacts')]
final class PublicArtifactApiSourceController extends AbstractController
{
    public function __construct(
        private readonly ArtifactApiSourceService $sources,
        #[Autowire(service: 'limiter.artifacts_api_sources')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/{slug}/sources/{name}', name: 'api_public_artifact_api_source', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}', 'name' => '[A-Za-z_$][A-Za-z0-9_$-]{0,63}'])]
    public function read(string $slug, string $name, Request $request): JsonResponse
    {
        $limit = $this->limiter->create($request->getClientIp() ?: 'anon')->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Trop de requêtes, réessayez dans un instant.');
        }
        $user = $this->getUser();
        $visitor = $request->query->all('p');
        $linkToken = $request->query->getString('k') ?: null;

        $response = new JsonResponse(['data' => $this->sources->read($slug, $linkToken, $user instanceof User ? $user : null, $name, $visitor)]);
        // Lecture anonyme : la réponse ne dépend que de l'URL (paramètres compris), cache partagé court.
        $shared = $linkToken === null && !$user instanceof User;
        $response->headers->set('Cache-Control', $shared ? 'public, max-age=60' : 'private, max-age=60');

        return $response;
    }
}
