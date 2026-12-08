<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ArtifactStandaloneExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Téléchargement d'une app autonome construite par l'outil MCP `export_standalone_app` : adresse secrète
 * (jeton aléatoire de 192 bits), valable ArtifactStandaloneExporter::RETENTION_S, sans connexion.
 */
final class PublicStandaloneController extends AbstractController
{
    public function __construct(private readonly ArtifactStandaloneExporter $exporter)
    {
    }

    #[Route('/api/public/standalone/{token}', name: 'api_public_standalone_download', methods: ['GET'], requirements: ['token' => '[a-f0-9]{48}'])]
    public function download(string $token): BinaryFileResponse
    {
        $file = $this->exporter->find($token) ?? throw new NotFoundHttpException('Export introuvable ou expiré.');
        $response = new BinaryFileResponse($file['path'], 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            // Jamais exécuté sur l'origine de l'API : toujours téléchargé.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file['filename']);

        return $response;
    }
}
