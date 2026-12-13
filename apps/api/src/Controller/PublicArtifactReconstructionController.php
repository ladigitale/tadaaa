<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Artifact;
use App\Entity\User;
use App\Service\ArtifactService;
use App\Service\PhotoReconstructionStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reconstruction photogrammétrique des photos d'un visiteur (composant `sonic-reconstruct`) :
 *   POST /{slug}/reconstructions                    {"size": octets du ZIP} → {id, partBytes, parts}
 *   POST /{slug}/reconstructions/{id}/parts/{n}     morceau n du ZIP (corps brut, 16 Mo au plus)
 *   GET  /{slug}/reconstructions/{id}               état : uploading|queued|running|done|failed, progression
 *   GET  /{slug}/reconstructions/{id}/files/{nom}   dataset.zip (jeu COLMAP pour Brush) ou points.ply
 * Seul un artefact lisible par le visiteur et dont le document contient `sonic-reconstruct` accepte un envoi.
 * Les photos et résultats sont supprimés au bout de la rétention (24 h par défaut).
 */
#[Route('/api/public/artifacts/{slug}/reconstructions', requirements: ['slug' => '[a-z0-9][a-z0-9-]{2,63}'])]
final class PublicArtifactReconstructionController extends AbstractController
{
    private const TAG = 'sonic-reconstruct';

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly PhotoReconstructionStore $store,
        #[Autowire(service: 'limiter.artifacts_public')]
        private readonly RateLimiterFactoryInterface $publicLimiter,
        #[Autowire(service: 'limiter.artifacts_reconstruct')]
        private readonly RateLimiterFactoryInterface $startLimiter,
        #[Autowire(service: 'limiter.artifacts_reconstruct_parts')]
        private readonly RateLimiterFactoryInterface $partsLimiter,
    ) {
    }

    #[Route('', name: 'api_public_artifact_reconstruction_start', methods: ['POST'])]
    public function start(string $slug, Request $request): JsonResponse
    {
        $artifact = $this->acceptingArtifact($slug, $request);
        $raw = $request->getContent();
        $body = \strlen($raw) <= 1024 ? json_decode($raw, true) : null;
        if (!\is_array($body) || !\is_int($body['size'] ?? null)) {
            throw new BadRequestHttpException('Corps attendu : {"size": taille du ZIP en octets}.');
        }
        $this->consume($this->startLimiter, $request, 'Trop de reconstructions demandées : réessayez dans une heure.');

        return $this->noStore($this->json($this->store->start((string) $artifact->getId(), $slug, $body['size']), Response::HTTP_CREATED));
    }

    #[Route('/{id}/parts/{n}', name: 'api_public_artifact_reconstruction_part', methods: ['POST'], requirements: ['id' => '[a-f0-9]{32}', 'n' => '\d{1,2}'])]
    public function part(string $slug, string $id, int $n, Request $request): JsonResponse
    {
        $this->consume($this->partsLimiter, $request, 'Trop d’envois : réessayez plus tard.');
        $artifact = $this->readable($slug, $request);
        $length = (int) $request->headers->get('Content-Length', '0');
        if ($length > PhotoReconstructionStore::PART_BYTES) {
            throw new BadRequestHttpException('Morceau trop volumineux (16 Mo max).');
        }
        $body = $request->getContent(true);

        return $this->noStore($this->json($this->store->addPart((string) $artifact->getId(), $id, $n, $body)));
    }

    #[Route('/{id}', name: 'api_public_artifact_reconstruction_status', methods: ['GET'], requirements: ['id' => '[a-f0-9]{32}'])]
    public function status(string $slug, string $id, Request $request): JsonResponse
    {
        $this->consume($this->publicLimiter, $request, 'Trop de requêtes, réessayez dans quelques secondes.');
        $artifact = $this->readable($slug, $request);

        return $this->noStore($this->json($this->store->status((string) $artifact->getId(), $id)));
    }

    #[Route('/{id}/files/{name}', name: 'api_public_artifact_reconstruction_file', methods: ['GET'], requirements: ['id' => '[a-f0-9]{32}', 'name' => 'dataset\.zip|points\.ply'])]
    public function download(string $slug, string $id, string $name, Request $request): Response
    {
        $this->consume($this->publicLimiter, $request, 'Trop de requêtes, réessayez dans quelques secondes.');
        $artifact = $this->readable($slug, $request);
        $file = $this->store->file((string) $artifact->getId(), $id, $name);
        $response = new BinaryFileResponse($file['path'], 200, ['Content-Type' => $file['type']], false, ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'reconstruction-'.substr($id, 0, 8).'-'.$name);
        $response->headers->set('Cache-Control', 'private, max-age=3600');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    #[Route('', name: 'api_public_artifact_reconstruction_options', methods: ['OPTIONS'])]
    #[Route('/{path}', name: 'api_public_artifact_reconstruction_options_sub', methods: ['OPTIONS'], requirements: ['path' => '.+'])]
    public function options(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function readable(string $slug, Request $request): Artifact
    {
        $user = $this->getUser();

        return $this->artifacts->resolveReadableArtifact($slug, $request->query->getString('k') ?: null, $user instanceof User ? $user : null);
    }

    /** Artefact lisible dont la version en ligne utilise `sonic-reconstruct` (sinon aucun envoi). */
    private function acceptingArtifact(string $slug, Request $request): Artifact
    {
        $artifact = $this->readable($slug, $request);
        $document = $this->artifacts->versionWireDocument($artifact, $artifact->getLiveVersion());
        if (!str_contains((string) json_encode($document), '"'.self::TAG.'"')) {
            throw new AccessDeniedHttpException('Cet artefact n’envoie pas de photos à reconstruire.');
        }

        return $artifact;
    }

    private function consume(RateLimiterFactoryInterface $factory, Request $request, string $message): void
    {
        $limit = $factory->create($request->getClientIp() ?: 'anon')->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), $message);
        }
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
