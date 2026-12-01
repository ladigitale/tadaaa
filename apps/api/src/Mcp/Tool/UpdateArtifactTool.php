<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use App\Mcp\Processor\ArtifactMcpProcessor;

#[ApiResource(operations: [])]
#[McpTool(
    name: 'update_artifact',
    description: <<<'DESC'
Met à jour un artefact existant (`id` ou `slug`). Fournir `document` (version complète) OU une modification partielle du document courant : `ops` (JSON Patch RFC 6902, chemins JSON Pointer, ex. {"op":"replace","path":"/data/transforms/lb","value":"…"}) et/ou `edits` ([{path, old, new, all?}] : remplace une sous-chaîne `old` dans la chaîne située à `path`, idéal pour retoucher un shader ou un réducteur sans renvoyer tout le document ; `old` doit être unique sauf all:true). Tout ou rien, le résultat est validé. `draft:true` enregistre une version de travail SANS la mettre en ligne : le public garde la version précédente, les éditeurs voient le brouillon (get_artifact, render_artifact, simulate_store, viewer avec ?draft=1) ; `promote_artifact` la met ensuite en ligne. Fournir aussi, si besoin, `title`, `visibility`, `description`, `newSlug` (nouvelle adresse : minuscules, chiffres et tirets ; l'ancienne adresse cesse de répondre, la sauvegarde locale et les collections suivent l'artefact), `tags` (catégories : noms d'étiquettes de l'espace, la première est celle des cartes de la vitrine ; la liste remplace la précédente, `[]` les retire).

`opsFrom` ({url, sha256?}) : charge une liste d'ops JSON Patch (tableau JSON, 2 Mo max) depuis une URL https d'un hôte autorisé (raw.githubusercontent.com, gist.githubusercontent.com), appliquée AVANT les `ops` / `edits` donnés : pour une refonte qui touche des centaines de nœuds sans recopier le patch dans l'appel. `move` et `copy` (RFC 6902) sont acceptés.

`fetch` ([{name, url, encoding?, sha256?}]) : charge des fichiers (`files`) depuis une URL https d'un hôte autorisé (raw.githubusercontent.com, gist.githubusercontent.com) AVANT les ops/edits, pour ne pas recopier à la main un gros binaire : `name` = nom du fichier (ex. `plateau.b64`), `encoding` = `base64` (octets encodés, ex. un .glb) ou `text` (défaut), `sha256` = empreinte attendue des octets reçus (recommandé). Peut s'utiliser seul.

Retourne `{id, slug, url, version}`.

Exemples :
```json
{"slug":"mon-artefact","document":{...},"note":"Correction libellés"}
{"slug":"mon-artefact","edits":[{"path":"/data/transforms/tick","old":"$v*2","new":"$v*3"}],"note":"Vitesse"}
```
DESC,
    processor: ArtifactMcpProcessor::class,
    annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
)]
final class UpdateArtifactTool
{
    /**
     * @param array<string, mixed>|null $document
     * @param list<mixed>|null         $ops
     * @param list<mixed>|null         $edits
     * @param list<mixed>|null         $fetch
     * @param array<string, mixed>|null $opsFrom
     * @param list<string>|string|null  $tags noms ; une chaîne (JSON ou « Jeu, 3D ») est aussi acceptée
     */
    public function __construct(
        public ?string $id = null,
        public ?string $slug = null,
        public ?array $document = null,
        public ?string $title = null,
        public ?string $visibility = null,
        public ?string $description = null,
        public ?string $note = null,
        public ?array $ops = null,
        public ?array $edits = null,
        public ?bool $draft = null,
        public ?array $fetch = null,
        public ?array $opsFrom = null,
        public array|string|null $tags = null,
        public ?string $newSlug = null,
    ) {
    }
}
