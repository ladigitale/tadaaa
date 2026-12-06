<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use App\Mcp\Processor\ArtifactMcpProcessor;

#[ApiResource(operations: [])]
#[McpTool(
    name: 'get_artifact_stats',
    description: 'Statistiques d’usage anonymes d’un artefact publié (`id` ou `slug`) sur les `days` derniers jours (1…365, 30 par défaut) : ouvertures par jour (`days`), totaux, appareil (mobile / desktop), provenance (hôte du référent ou direct), temps passé (tranches et médiane), et valeurs atteintes des noms déclarés dans `data.stats.track` (`track` : {nom: {valeur: n}}, au plus 64 valeurs par jour, le reste dans « autre »). Comptages agrégés par jour, sans cookie ni identifiant de visiteur. Droits : modifier l’artefact.',
    processor: ArtifactMcpProcessor::class,
    annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
)]
final class GetArtifactStatsTool
{
    public function __construct(
        public ?string $id = null,
        public ?string $slug = null,
        public ?int $days = null,
    ) {
    }
}
