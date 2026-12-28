<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\ArtifactDataService;
use App\Service\ArtifactDocumentValidator;
use App\Service\ArtifactIo;
use App\Service\ArtifactRunService;
use App\Service\ArtifactService;
use App\Service\JsonShape;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/artifacts')]
#[IsGranted('ROLE_USER')]
final class ArtifactController extends AbstractController
{
    /** Les objets vides des documents (`\stdClass`, voir JsonShape) restent `{}` en sortie. */
    private const JSON_CONTEXT = ['preserve_empty_objects' => true];

    public function __construct(
        private readonly ArtifactService $artifacts,
        private readonly ArtifactDataService $artifactData,
        private readonly ArtifactDocumentValidator $validator,
        private readonly ArtifactRunService $runs,
        private readonly \App\Service\ArtifactRunStreamService $streams,
        private readonly \App\Service\ArtifactRunLinkService $runLinks,
    ) {
    }

    #[Route('', name: 'api_artifacts_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $datasetId = $request->query->getString('dataset') ?: null;

        return $this->json(['member' => $this->artifacts->listForUser($user, $datasetId)]);
    }

    #[Route('', name: 'api_artifacts_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = $this->jsonBody($request);
        $datasetId = $body['datasetId'] ?? null;
        $title = $body['title'] ?? null;
        $document = $body['document'] ?? null;
        if (!\is_string($title) || !\is_array($document)) {
            throw new BadRequestHttpException('title et document sont requis.');
        }
        if (!\is_string($datasetId) || $datasetId === '') {
            $datasetId = $this->artifacts->artifactStoreFor($user)->getId()->toRfc4122();
        }

        $created = $this->artifacts->create(
            $user,
            $datasetId,
            $title,
            $document,
            \is_string($body['slug'] ?? null) ? $body['slug'] : null,
            \is_string($body['visibility'] ?? null) ? $body['visibility'] : 'private',
            \is_string($body['description'] ?? null) ? $body['description'] : null,
            $request->getClientIp(),
            JsonShape::emptyObjectPathsInJson($request->getContent(), '/document'),
            \is_array($body['tags'] ?? null) ? $body['tags'] : null,
        );

        return $this->json($created, 201, [], self::JSON_CONTEXT);
    }

    #[Route('/validate', name: 'api_artifacts_validate', methods: ['POST'])]
    public function validate(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        $document = $body['document'] ?? $body;

        return $this->json($this->validator->validate($document));
    }

    #[Route('/{id}', name: 'api_artifacts_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifacts->getForUser($user, $id), 200, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}', name: 'api_artifacts_patch', methods: ['PATCH'])]
    public function patch(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifacts->patch($user, $id, $this->jsonBody($request), $request->getClientIp()));
    }

    #[Route('/{id}', name: 'api_artifacts_delete', methods: ['DELETE'])]
    public function delete(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->artifacts->delete($user, $id, $request->getClientIp());

        return $this->json(null, 204);
    }

    #[Route('/{id}/document', name: 'api_artifacts_put_document', methods: ['PUT'])]
    public function putDocument(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = $this->jsonBody($request);
        $document = $body['document'] ?? null;
        if (!\is_array($document)) {
            throw new BadRequestHttpException('document requis.');
        }
        $note = \is_string($body['note'] ?? null) ? $body['note'] : null;

        return $this->json(
            $this->artifacts->putDocument(
                $user,
                $id,
                $document,
                $note,
                $request->getClientIp(),
                JsonShape::emptyObjectPathsInJson($request->getContent(), '/document'),
            ),
            200,
            [],
            self::JSON_CONTEXT,
        );
    }

    #[Route('/{id}/versions', name: 'api_artifacts_versions', methods: ['GET'])]
    public function versions(string $id): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json(['member' => $this->artifacts->listVersions($user, $id)]);
    }

    #[Route('/{id}/versions/{n}/restore', name: 'api_artifacts_restore', methods: ['POST'], requirements: ['n' => '\\d+'])]
    public function restore(string $id, int $n, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifacts->restoreVersion($user, $id, $n, $request->getClientIp()), 200, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}/rotate-link', name: 'api_artifacts_rotate_link', methods: ['POST'])]
    public function rotateLink(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifacts->rotateLink($user, $id, $request->getClientIp()));
    }

    /** Ouvre / prolonge une collecte contrôlée. Corps : {"minutes": 60, "maxRecords": 40?} */
    #[Route('/{id}/collections/{name}/intake', name: 'api_artifacts_intake_open', methods: ['POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function openIntake(string $id, string $name, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = $request->getContent() === '' ? [] : $this->jsonBody($request);
        $minutes = \is_int($body['minutes'] ?? null) ? $body['minutes'] : 60;
        $max = \is_int($body['maxRecords'] ?? null) ? $body['maxRecords'] : null;

        return $this->json($this->artifactData->openIntake($user, $id, $name, $minutes, $max));
    }

    /** Ferme la collecte (`?purge=1` supprime aussi tous les records). */
    #[Route('/{id}/collections/{name}/intake', name: 'api_artifacts_intake_close', methods: ['DELETE'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function closeIntake(string $id, string $name, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifactData->closeIntake($user, $id, $name, $request->query->getBoolean('purge')));
    }

    /** Régénère le lien secret de lecture d'une collection non publique. */
    #[Route('/{id}/collections/{name}/rotate-read-token', name: 'api_artifacts_rotate_read_token', methods: ['POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function rotateReadToken(string $id, string $name): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifactData->rotateReadToken($user, $id, $name));
    }

    #[Route('/{id}/collections/{name}/records', name: 'api_artifacts_records_list', methods: ['GET'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function listRecords(string $id, string $name): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json(['member' => $this->artifactData->readForUser($user, $id, $name)]);
    }

    #[Route('/{id}/collections/{name}/records', name: 'api_artifacts_records_create', methods: ['POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function createRecord(string $id, string $name, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = $this->jsonBody($request);
        $data = $body['data'] ?? $body;
        if (!\is_array($data)) {
            throw new BadRequestHttpException('data requis.');
        }

        return $this->json($this->artifactData->createRecord($user, $id, $name, $data), 201);
    }

    #[Route('/{id}/collections/{name}/records/{recordId}', name: 'api_artifacts_records_patch', methods: ['PATCH'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function patchRecord(string $id, string $name, string $recordId, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = $this->jsonBody($request);
        $data = $body['data'] ?? $body;
        if (!\is_array($data)) {
            throw new BadRequestHttpException('data requis.');
        }

        return $this->json($this->artifactData->updateRecord($user, $id, $name, $recordId, $data));
    }

    /** Valide un envoi en attente d'une collecte `moderated`. */
    #[Route('/{id}/collections/{name}/records/{recordId}/approve', name: 'api_artifacts_records_approve', methods: ['POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function approveRecord(string $id, string $name, string $recordId): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->artifactData->approveRecord($user, $id, $name, $recordId));
    }

    #[Route('/{id}/collections/{name}/records/{recordId}', name: 'api_artifacts_records_delete', methods: ['DELETE'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])]
    public function deleteRecord(string $id, string $name, string $recordId): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->artifactData->deleteRecord($user, $id, $name, $recordId);

        return $this->json(null, 204);
    }

    /** @return JsonResponse {member: [{name, contentType, sizeBytes, sha256, ref}]} */
    #[Route('/{id}/assets', name: 'api_artifacts_assets_list', methods: ['GET'], requirements: ['id' => '[A-Za-z0-9-]+'])]
    public function listAssets(string $id): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json(['member' => $this->artifacts->listAssets($user, $id)]);
    }

    /**
     * Envoi d'un asset : corps = octets bruts du fichier (le type est déduit du nom et vérifié sur le contenu).
     * Pratique depuis un script ou la CI : `curl -T logo.png -H "Authorization: Bearer …" …/assets/logo.png`.
     */
    #[Route('/{id}/assets/{name}', name: 'api_artifacts_assets_put', methods: ['PUT'], requirements: ['id' => '[A-Za-z0-9-]+', 'name' => '[a-z0-9][a-z0-9._-]{0,63}'])]
    public function putAsset(string $id, string $name, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $meta = $this->artifacts->putAsset($user, $id, $name, $request->getContent(), $request->getClientIp());

        return $this->json($meta, 201);
    }

    #[Route('/{id}/assets/{name}', name: 'api_artifacts_assets_delete', methods: ['DELETE'], requirements: ['id' => '[A-Za-z0-9-]+', 'name' => '[a-z0-9][a-z0-9._-]{0,63}'])]
    public function deleteAsset(string $id, string $name, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->artifacts->deleteAsset($user, $id, $name, $request->getClientIp());

        return $this->json(null, 204);
    }

    /** Contrat d'entrées / sorties (bloc `io`) : 404 si l'artefact n'en déclare pas. */
    #[Route('/{id}/io', name: 'api_artifacts_io', methods: ['GET'])]
    public function io(string $id): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $contract = $this->runs->contract($user, $id);
        if ($contract === null) {
            return $this->json(['message' => 'Cet artefact ne déclare pas de contrat io.'], 404);
        }

        return $this->json($contract, 200, [], self::JSON_CONTEXT);
    }

    /** Description OpenAPI 3.1 de l'artefact-outil (n8n, Make, client généré…). */
    #[Route('/{id}/openapi.json', name: 'api_artifacts_openapi', methods: ['GET'])]
    public function openApi(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $contract = $this->runs->contract($user, $id);
        if ($contract === null) {
            return $this->json(['message' => 'Cet artefact ne déclare pas de contrat io.'], 404);
        }
        $slug = (string) ($this->runs->slugFor($id));

        return $this->json(ArtifactIo::openApi($contract, $slug, $request->getSchemeAndHttpHost()), 200, [], self::JSON_CONTEXT);
    }

    /** Lance un run : {"input": {…}, "mode": "headless"}. */
    #[Route('/{id}/runs', name: 'api_artifacts_runs_create', methods: ['POST'])]
    public function createRun(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        // Décodage objet : les {} de l'entrée restent des objets pour le réducteur.
        $body = json_decode($request->getContent() ?: '{}', false);
        if (!$body instanceof \stdClass) {
            throw new BadRequestHttpException('JSON object expected.');
        }
        $mode = isset($body->mode) && \is_string($body->mode) ? $body->mode : null;
        $run = $this->runs->run($user, $id, $body->input ?? new \stdClass(), $mode);

        return $this->json($run, $run['status'] === 'completed' ? 201 : 200, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}/runs', name: 'api_artifacts_runs_list', methods: ['GET'])]
    public function listRuns(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json(['member' => $this->runs->listRuns($user, $id, $request->query->getInt('limit', 20))], 200, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}/runs/{runId}/files/{name}', name: 'api_artifacts_runs_file', methods: ['GET'])]
    public function runFile(string $id, string $runId, string $name): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $run = $this->runs->get($user, $runId);
        if ($run['slug'] !== $id && $run['artifactId'] !== $id) {
            return $this->json(['message' => 'Run introuvable.'], 404);
        }
        $file = $this->runs->readFile($user, $runId, $name);

        return new Response($file['data'], 200, [
            'Content-Type' => $file['contentType'],
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
            'ETag' => '"'.$file['sha256'].'"',
        ]);
    }

    #[Route('/{id}/runs/{runId}/cancel', name: 'api_artifacts_runs_cancel', methods: ['POST'])]
    public function cancelRun(string $id, string $runId): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $run = $this->runs->get($user, $runId);
        if ($run['slug'] !== $id && $run['artifactId'] !== $id) {
            return $this->json(['message' => 'Run introuvable.'], 404);
        }

        return $this->json($this->runs->cancel($user, $runId), 200, [], self::JSON_CONTEXT);
    }

    /** Messages du flux d'un run (io.stream), envoyés par un membre du jeu. Corps : message, liste ou {events}. */
    #[Route('/{id}/runs/{runId}/events', name: 'api_artifacts_runs_events', methods: ['POST'])]
    public function streamEvents(string $id, string $runId, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $run = $this->runs->get($user, $runId);
        if ($run['slug'] !== $id && $run['artifactId'] !== $id) {
            return $this->json(['message' => 'Run introuvable.'], 404);
        }
        $body = json_decode($request->getContent() ?: 'null', false);

        return $this->json($this->streams->emitAsUser($user, $runId, $body), 202, [], self::JSON_CONTEXT);
    }

    /** Relie la file d'envoi de ce run au flux d'un autre : {"toRunId": "…", "map": "JSONata"?}. */
    #[Route('/{id}/runs/{runId}/links', name: 'api_artifacts_runs_links_create', methods: ['POST'])]
    public function createRunLink(string $id, string $runId, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = json_decode($request->getContent() ?: '{}', true);
        if (!\is_array($body) || !\is_string($body['toRunId'] ?? null)) {
            return $this->json(['message' => 'JSON attendu : {"toRunId": "…", "map": "…"?}.'], 400);
        }

        return $this->json($this->runLinks->create($user, $runId, $body['toRunId'], \is_string($body['map'] ?? null) ? $body['map'] : null), 201, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}/runs/{runId}/links/{linkId}', name: 'api_artifacts_runs_links_delete', methods: ['DELETE'])]
    public function deleteRunLink(string $id, string $runId, string $linkId): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->runLinks->delete($user, $linkId), 200, [], self::JSON_CONTEXT);
    }

    #[Route('/{id}/runs/{runId}', name: 'api_artifacts_runs_get', methods: ['GET'])]
    public function getRun(string $id, string $runId): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $run = $this->runs->get($user, $runId);
        if ($run['slug'] !== $id && $run['artifactId'] !== $id) {
            return $this->json(['message' => 'Run introuvable.'], 404);
        }

        return $this->json($run, 200, [], self::JSON_CONTEXT);
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        /** @var mixed $body */
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body)) {
            throw new BadRequestHttpException('JSON object expected.');
        }

        return $body;
    }
}
