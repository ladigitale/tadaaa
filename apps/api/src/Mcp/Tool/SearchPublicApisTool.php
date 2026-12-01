<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use App\Mcp\Processor\ArtifactMcpProcessor;

#[ApiResource(operations: [])]
#[McpTool(
    name: 'search_public_apis',
    description: <<<'DESC'
Catalogue d'APIs publiques sans clé (météo, géocodage, séismes, soleil, pays, Wikipédia, livres, musées, quiz, taux de change, données publiques françaises) qu'un artefact publié peut interroger en direct.

- Sans argument : index `{categories, apis: [{id, label, category, endpoints}]}`.
- `query` (mots, français ou anglais) et/ou `category` : détail des APIs trouvées (6 au plus) avec, pour chaque endpoint, ses paramètres, ceux qui sont obligatoires et un exemple.

Dans le document : `data.sources.<nom> = {api, endpoint, params, vary?: {param: "dp.chemin"}, key?, refresh?}` (règle « donnees » du catalogue). Jamais d'URL libre.
DESC,
    processor: ArtifactMcpProcessor::class,
    annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
)]
final class SearchPublicApisTool
{
    public function __construct(
        public string $query = '',
        public string $category = '',
    ) {
    }
}
