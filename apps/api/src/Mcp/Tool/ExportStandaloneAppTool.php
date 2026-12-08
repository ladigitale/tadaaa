<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use App\Mcp\Processor\ArtifactMcpProcessor;

#[ApiResource(operations: [])]
#[McpTool(
    name: 'export_standalone_app',
    description: <<<'DESC'
Construit l'app autonome d'un artefact : un seul fichier HTML (viewer, modules, données des collections lisibles, assets, icônes et polices compris) qui s'ouvre hors ligne, même si le site est coupé, et qu'on peut envoyer à quelqu'un. Ouvert avec internet, le fichier charge la dernière version publiée si l'artefact est public ou par lien (un toast le signale) ; un artefact privé garde la version exportée.

Fournir `slug` ou `id` (artefact dont tu es membre). `theme` (optionnel) : thème Concorde du fichier.

Retourne `{ok, url, filename, sizeBytes, version, visibility, updatesOnline, assets, addons, expiresAt, note}` : `url` télécharge le fichier (sans connexion, adresse secrète valable 24 h) ; la donner telle quelle à l'utilisateur. Compter 2 à 20 Mo selon les modules utilisés (3D, audio, IA…). Les médias externes hors CDN restent en ligne.
DESC,
    processor: ArtifactMcpProcessor::class,
    annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
)]
final class ExportStandaloneAppTool
{
    public function __construct(
        public ?string $id = null,
        public ?string $slug = null,
        public ?string $theme = null,
    ) {
    }
}
