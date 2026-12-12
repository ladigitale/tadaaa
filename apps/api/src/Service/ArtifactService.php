<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\ArtifactVisibility;
use App\Entity\AuditLog;
use App\Entity\Dataset;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use App\Repository\DatasetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

final class ArtifactService
{
    private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{2,63}$/';

    /** Chemins du viewer Artefacts (routes et fichiers statiques) : jamais des slugs. */
    public const RESERVED_SLUGS = ['admin', 'cloud', 'demarrer', 'embed', 'assets'];

    public function __construct(
        private readonly ArtifactRepository $artifacts,
        private readonly ArtifactVersionRepository $versions,
        private readonly DatasetRepository $datasets,
        private readonly DatasetAccessService $access,
        private readonly ArtifactDocumentValidator $validator,
        private readonly StorageQuota $quota,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $em,
        private readonly ArtifactDataService $artifactData,
        private readonly ArtifactScriptsCatalog $scriptsCatalog,
        private readonly ArtifactAssets $assets,
        #[Autowire('%env(ARTIFACTS_PUBLIC_URL)%')]
        private readonly string $publicBaseUrl,
        /** Hôte public de l'API pour les URL d'assets ; vide = celui de la requête. */
        #[Autowire('%env(ARTIFACT_ASSETS_BASE_URL)%')]
        private readonly string $assetsBaseUrl = '',
        private readonly ?ArtifactValidationStats $stats = null,
        private readonly ?ArtifactTags $tags = null,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(User $user, ?string $datasetId = null): array
    {
        $dataset = null;
        if ($datasetId !== null && $datasetId !== '') {
            $dataset = $this->requireReadableDataset($user, $datasetId);
        }

        return array_map(
            fn (Artifact $a): array => $this->serializeSummary($a),
            $this->artifacts->findAccessibleForUser($user, $dataset),
        );
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string>         $emptyObjects pointeurs des objets vides du JSON reçu ({@see JsonShape})
     *
     * @return array<string, mixed>
     */
    public function create(
        User $user,
        string $datasetId,
        string $title,
        array $document,
        ?string $slug = null,
        string $visibility = 'private',
        ?string $description = null,
        ?string $ip = null,
        array $emptyObjects = [],
        array|string|null $tags = null,
    ): array {
        $dataset = $this->requireWritableDataset($user, $datasetId);
        $tagNames = ArtifactTags::normalizeNames($tags);
        $vis = $this->parseVisibility($visibility);
        $result = $this->validator->validate($document);
        $this->stats?->record(ArtifactValidationStats::SOURCE_SAVE, $result, $result['valid'] ? ArtifactUiRules::lint($document) : []);
        if (!$result['valid']) {
            throw new BadRequestHttpException('Document SDUI invalide : '.$this->formatErrors($result['errors']));
        }

        $delta = \strlen((string) json_encode($document));
        $this->quota->assertCanGrow($dataset->getOwner(), $delta);

        $finalSlug = $this->allocateSlug($slug, $title);
        $artifact = new Artifact($dataset, $user, $finalSlug, $title);
        $artifact->setDescription($description);
        $artifact->setVisibility($vis);
        $artifact->setConcordeVersion($this->validator->concordeVersion());
        if ($tagNames !== []) {
            $this->tags?->assign($artifact, $tagNames);
        }
        if ($vis === ArtifactVisibility::Link) {
            $artifact->setLinkToken($this->newLinkToken());
        }

        $emptyObjects = JsonShape::filter($document, $emptyObjects);
        $version = new ArtifactVersion($artifact, 1, $document, $user, 'Publication initiale', $emptyObjects);
        $artifact->setCurrentVersion(1);
        $this->em->persist($artifact);
        $this->em->persist($version);
        $this->em->flush();
        $this->artifactData->syncCollectionsFromDocument($artifact, $document);

        $this->audit->log($dataset->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.publish', [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'visibility' => $vis->value,
            'version' => 1,
        ], $ip);

        return $this->serializeDetail($artifact, $document, $emptyObjects);
    }

    /**
     * Jeu dédié aux artefacts (créé à la demande, non supprimable).
     */
    public function artifactStoreFor(User $user): Dataset
    {
        $existing = $this->datasets->findOneBy(['owner' => $user, 'artifactStore' => true]);
        if ($existing instanceof Dataset) {
            return $existing;
        }

        $name = 'Artefacts';
        if ($this->datasets->findOneByNameForUser($user, $name) !== null) {
            $name = 'Artefacts (stockage)';
        }
        $dataset = new Dataset($name);
        $dataset->setOwner($user);
        $dataset->setArtifactStore(true);
        $this->em->persist($dataset);
        if ($user->getActiveDataset() === null) {
            $user->setActiveDataset($dataset);
        }
        $this->em->flush();

        return $dataset;
    }

    /** @return array<string, mixed> */
    public function getForUser(User $user, string $idOrSlug, ?int $versionNumber = null): array
    {
        $artifact = $this->requireReadableArtifact($user, $idOrSlug);
        $n = $versionNumber ?? $artifact->getCurrentVersion();
        $version = $this->versions->findOneForArtifactVersion($artifact, $n);
        if ($version === null) {
            throw new NotFoundHttpException('Version introuvable.');
        }

        return $this->serializeDetail($artifact, $version->getDocument(), $version->getEmptyObjects());
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array<string, mixed>
     */
    public function patch(User $user, string $idOrSlug, array $patch, ?string $ip = null): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);

        if (isset($patch['title']) && \is_string($patch['title'])) {
            $title = trim($patch['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                throw new BadRequestHttpException('title invalide.');
            }
            $artifact->setTitle($title);
        }
        if (\array_key_exists('description', $patch)) {
            $desc = $patch['description'];
            $artifact->setDescription(\is_string($desc) ? $desc : null);
        }
        if (\array_key_exists('tags', $patch) && $this->tags !== null) {
            $this->tags->assign($artifact, ArtifactTags::normalizeNames($patch['tags']));
        }
        if (isset($patch['slug']) && \is_string($patch['slug'])) {
            $slug = strtolower(trim($patch['slug']));
            if (!preg_match(self::SLUG_PATTERN, $slug)) {
                throw new BadRequestHttpException('slug invalide.');
            }
            if (\in_array($slug, self::RESERVED_SLUGS, true) || $this->artifacts->slugExists($slug, $artifact)) {
                throw new BadRequestHttpException('slug déjà utilisé.');
            }
            $artifact->setSlug($slug);
        }
        if (isset($patch['visibility']) && \is_string($patch['visibility'])) {
            $vis = $this->parseVisibility($patch['visibility']);
            $artifact->setVisibility($vis);
            if ($vis === ArtifactVisibility::Link && ($artifact->getLinkToken() === null || $artifact->getLinkToken() === '')) {
                $artifact->setLinkToken($this->newLinkToken());
            }
            if ($vis !== ArtifactVisibility::Link) {
                // keep token for restore to link later
            }
            $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.visibility', [
                'artifactId' => $artifact->getId()->toRfc4122(),
                'visibility' => $vis->value,
            ], $ip);
        }

        $this->em->flush();

        return $this->serializeSummary($artifact);
    }

    public function delete(User $user, string $idOrSlug, ?string $ip = null): void
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        $owner = $artifact->getDataset()->getOwner();
        $meta = [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
        ];
        $this->em->remove($artifact);
        $this->em->flush();
        $this->audit->log($owner, AuditLog::CATEGORY_ARTIFACT, 'artifact.delete', $meta, $ip);
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string>         $emptyObjects pointeurs des objets vides du JSON reçu ({@see JsonShape})
     *
     * @return array<string, mixed>
     */
    public function putDocument(User $user, string $idOrSlug, array $document, ?string $note = null, ?string $ip = null, array $emptyObjects = [], bool $draft = false): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        $result = $this->validator->validate($document);
        $this->stats?->record(ArtifactValidationStats::SOURCE_SAVE, $result, $result['valid'] ? ArtifactUiRules::lint($document) : []);
        if (!$result['valid']) {
            throw new BadRequestHttpException('Document SDUI invalide : '.$this->formatErrors($result['errors']));
        }

        $delta = \strlen((string) json_encode($document));
        $this->quota->assertCanGrow($artifact->getDataset()->getOwner(), $delta);

        $next = $artifact->getCurrentVersion() + 1;
        $emptyObjects = JsonShape::filter($document, $emptyObjects);
        $version = new ArtifactVersion($artifact, $next, $document, $user, $note, $emptyObjects);
        $previous = $artifact->getCurrentVersion();
        $live = $artifact->getLiveVersion(); // avant de changer la version courante
        $artifact->setCurrentVersion($next);
        // Brouillon : le public garde la version en ligne ; sinon cette version devient la version en ligne.
        $artifact->setLiveVersion($draft && $previous > 0 ? $live : null);
        $artifact->setConcordeVersion($this->validator->concordeVersion());
        $this->em->persist($version);
        $this->em->flush();
        if (!$draft || $previous === 0) {
            // Les collections (collecte, lecture publique) suivent la version en ligne seulement.
            $this->artifactData->syncCollectionsFromDocument($artifact, $document);
        }

        $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.update', [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'version' => $next,
            'draft' => $draft,
        ], $ip);

        return $this->serializeDetail($artifact, $document, $emptyObjects);
    }

    /**
     * Met en ligne le brouillon courant (la version la plus récente devient la version publique).
     *
     * @return array<string, mixed>
     */
    public function promoteDraft(User $user, string $idOrSlug, ?string $ip = null): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        if (!$artifact->hasDraft()) {
            throw new BadRequestHttpException('Aucun brouillon en attente : la version courante est déjà en ligne.');
        }
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getCurrentVersion());
        if ($version === null) {
            throw new NotFoundHttpException('Version introuvable.');
        }
        $artifact->setLiveVersion(null);
        $this->em->flush();
        $this->artifactData->syncCollectionsFromDocument($artifact, $version->getDocument());
        $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.promote', [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'version' => $artifact->getCurrentVersion(),
        ], $ip);

        return $this->serializeSummary($artifact);
    }

    /**
     * Modification partielle du document courant : JSON Patch (RFC 6902) puis remplacements de
     * sous-chaîne (`edits`), appliqués à une copie ; tout ou rien, puis {@see putDocument()}.
     *
     * @param list<mixed> $ops   opérations JSON Patch décodées en objets
     * @param list<mixed> $edits `{path, old, new, all?}` : remplace `old` (présent exactement une fois, sauf `all`) dans la chaîne au pointeur `path`
     *
     * @return array<string, mixed>
     */
    /**
     * @param array<string, string> $setFiles fichiers (`files`) à poser avant les ops/edits (nom => contenu)
     */
    public function patchDocument(User $user, string $idOrSlug, array $ops, array $edits = [], ?string $note = null, ?string $ip = null, bool $draft = false, array $setFiles = []): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        $version = $this->versions->findOneForArtifactVersion($artifact, $artifact->getCurrentVersion());
        if ($version === null) {
            throw new NotFoundHttpException('Version introuvable.');
        }
        $current = json_decode((string) json_encode($version->getWireDocument()), false);
        if ($setFiles !== [] && $current instanceof \stdClass) {
            if (!($current->files ?? null) instanceof \stdClass) {
                $current->files = new \stdClass();
            }
            foreach ($setFiles as $name => $content) {
                $current->files->{$name} = $content;
            }
        }
        try {
            $doc = $ops === [] ? $current : JsonPatch::apply($current, $ops);
            foreach (array_values($edits) as $i => $edit) {
                $doc = $this->applyStringEdit($doc, $edit, $i);
            }
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException('Patch invalide : '.$e->getMessage());
        }
        if (!$doc instanceof \stdClass) {
            throw new BadRequestHttpException('Patch invalide : le document doit rester un objet.');
        }
        $assoc = json_decode((string) json_encode($doc), true);

        return $this->putDocument($user, $idOrSlug, $assoc, $note, $ip, JsonShape::emptyObjectPaths($doc), $draft);
    }

    private function applyStringEdit(mixed $doc, mixed $edit, int $i): mixed
    {
        if (!$edit instanceof \stdClass || !\is_string($edit->path ?? null) || !\is_string($edit->old ?? null) || !\is_string($edit->new ?? null) || $edit->old === '') {
            throw new \InvalidArgumentException(sprintf('edits[%d] : {path, old, new} attendus (old non vide).', $i));
        }
        try {
            $text = JsonPatch::get($doc, $edit->path);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(sprintf('edits[%d] : %s', $i, $e->getMessage()));
        }
        if (!\is_string($text)) {
            throw new \InvalidArgumentException(sprintf('edits[%d] : %s n’est pas une chaîne.', $i, $edit->path));
        }
        $count = substr_count($text, $edit->old);
        $all = ($edit->all ?? false) === true;
        if ($count === 0) {
            throw new \InvalidArgumentException(sprintf('edits[%d] : texte `old` introuvable dans %s.', $i, $edit->path));
        }
        if ($count > 1 && !$all) {
            throw new \InvalidArgumentException(sprintf('edits[%d] : `old` apparaît %d fois dans %s (allonger le contexte ou all:true).', $i, $count, $edit->path));
        }

        return JsonPatch::apply($doc, [(object) ['op' => 'replace', 'path' => $edit->path, 'value' => str_replace($edit->old, $edit->new, $text)]]);
    }

    /** @return list<array<string, mixed>> */
    public function listVersions(User $user, string $idOrSlug): array
    {
        $artifact = $this->requireReadableArtifact($user, $idOrSlug);

        return array_map(
            static fn (ArtifactVersion $v): array => [
                'version' => $v->getVersion(),
                'createdAt' => $v->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'createdBy' => $v->getCreatedBy()->getEmail(),
                'note' => $v->getNote(),
                'current' => $v->getVersion() === $artifact->getCurrentVersion(),
                'live' => $v->getVersion() === $artifact->getLiveVersion(),
            ],
            $this->versions->findAllForArtifact($artifact),
        );
    }

    /** @return array<string, mixed> */
    public function restoreVersion(User $user, string $idOrSlug, int $n, ?string $ip = null): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        $old = $this->versions->findOneForArtifactVersion($artifact, $n);
        if ($old === null) {
            throw new NotFoundHttpException('Version introuvable.');
        }

        return $this->putDocument(
            $user,
            $artifact->getId()->toRfc4122(),
            $old->getDocument(),
            sprintf('Restauration de la version %d', $n),
            $ip,
            $old->getEmptyObjects(),
        );
    }

    /** @return array<string, mixed> */
    public function rotateLink(User $user, string $idOrSlug, ?string $ip = null): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        if ($artifact->getVisibility() !== ArtifactVisibility::Link) {
            throw new BadRequestHttpException('Rotation de lien réservée à la visibilité "link".');
        }
        $artifact->setLinkToken($this->newLinkToken());
        $this->em->flush();
        $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.rotate_link', [
            'artifactId' => $artifact->getId()->toRfc4122(),
        ], $ip);

        return $this->serializeSummary($artifact);
    }

    /**
     * Artefact lisible par ce visiteur (public, lien secret, ou membre du jeu) ; 404 sinon.
     * Sans charger la version : sert aux endpoints annexes (salons…) qui ne lisent pas le document.
     */
    public function resolveReadableArtifact(string $slug, ?string $linkToken, ?User $user): Artifact
    {
        $artifact = $this->artifacts->findOneBySlug($slug);
        if ($artifact === null) {
            throw new NotFoundHttpException('Artefact introuvable.');
        }

        $vis = $artifact->getVisibility();
        if ($vis === ArtifactVisibility::Public) {
            // ok
        } elseif ($vis === ArtifactVisibility::Link) {
            $expected = $artifact->getLinkToken();
            if ($expected === null || $linkToken === null || !hash_equals($expected, $linkToken)) {
                // JWT member of dataset may still read
                if ($user === null || $this->access->getRole($user, $artifact->getDataset()) === null) {
                    throw new NotFoundHttpException('Artefact introuvable.');
                }
            }
        } else { // private
            if ($user === null || $this->access->getRole($user, $artifact->getDataset()) === null) {
                throw new NotFoundHttpException('Artefact introuvable.');
            }
        }

        return $artifact;
    }

    /**
     * Références `@asset:<nom>` d'une valeur (ex. l'entrée d'un run) remplacées par l'URL publique des assets
     * de l'artefact, comme dans le document servi au viewer. Sans base d'URL connue : valeur inchangée.
     */
    public function expandAssetRefs(Artifact $artifact, mixed $value, ?string $requestBaseUrl = null): mixed
    {
        $assetBase = $this->assetsBaseUrl !== '' ? $this->assetsBaseUrl : ($requestBaseUrl ?? '');
        if ($assetBase === '') {
            return $value;
        }

        return ArtifactAssetRefs::expand(
            $value,
            $assetBase,
            $artifact->getSlug(),
            $this->assets->hashes($artifact),
            $artifact->getVisibility() === ArtifactVisibility::Link ? $artifact->getLinkToken() : null,
        );
    }

    /**
     * Noms d'assets référencés (`@asset:<nom>`) dans une valeur mais absents de l'artefact.
     *
     * @return list<string>
     */
    public function missingAssetRefs(Artifact $artifact, mixed $value): array
    {
        $refs = ArtifactAssetRefs::find($value);
        if ($refs === []) {
            return [];
        }
        $hashes = $this->assets->hashes($artifact);
        $missing = [];
        foreach ($refs as [, $name]) {
            if (!isset($hashes[$name])) {
                $missing[$name] = true;
            }
        }

        return array_keys($missing);
    }

    /**
     * Public / link / private (JWT member) read.
     *
     * @return array{body: array<string, mixed>, etag: string}
     */
    public function publicRead(string $slug, ?string $linkToken, ?User $user, bool $draft = false, ?string $requestBaseUrl = null): array
    {
        $artifact = $this->resolveReadableArtifact($slug, $linkToken, $user);

        // Brouillon : réservé aux membres du jeu ; le public voit toujours la version en ligne.
        $isMember = $user !== null && $this->access->getRole($user, $artifact->getDataset()) !== null;
        $shown = $draft && $isMember ? $artifact->getCurrentVersion() : $artifact->getLiveVersion();
        $version = $this->versions->findOneForArtifactVersion($artifact, $shown);
        if ($version === null) {
            throw new NotFoundHttpException('Artefact introuvable.');
        }

        $readableCollections = [];
        foreach ($artifact->getCollections() as $collection) {
            if ($collection->isPublicRead()) {
                $readableCollections[] = $collection->getName();
            }
        }

        $document = $version->getDocument();
        $scriptIds = \is_array($document) ? ($document['scripts'] ?? null) : null;
        $scriptAssets = $this->scriptsCatalog->resolve($scriptIds)['assets'];

        // Références @file: puis @asset: résolues pour le viewer (une clé de lien est jointe aux URL d'assets
        // d'un artefact « lien » : l'image ou le son chargés par le navigateur n'ont ni session ni en-tête).
        $document = $this->expandAssets($artifact, ArtifactFiles::expand($version->getWireDocument()), $requestBaseUrl);

        $body = [
            'id' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'title' => $artifact->getTitle(),
            'description' => $artifact->getDescription(),
            'tags' => $this->publicTags($artifact),
            'visibility' => $artifact->getVisibility()->value,
            'document' => $document,
            'scriptAssets' => $scriptAssets,
            'concordeVersion' => $artifact->getConcordeVersion(),
            'version' => $shown,
            'draft' => $draft && $isMember && $artifact->hasDraft(),
            'updatedAt' => $artifact->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'collections' => $readableCollections,
            'canWrite' => $user !== null && $this->access->getRole($user, $artifact->getDataset())?->canWrite() === true,
        ];
        $etag = '"'.sha1((string) json_encode($body)).'"';

        return ['body' => $body, 'etag' => $etag];
    }

    /** @return array<string, mixed> */
    /**
     * Références `@asset:nom` d'un morceau de document (ou du document entier) → URL publiques,
     * comme pour le viewer (document servi, patches d'un flux de run).
     */
    public function expandAssets(Artifact $artifact, mixed $value, ?string $requestBaseUrl = null): mixed
    {
        $assetBase = $this->assetsBaseUrl !== '' ? $this->assetsBaseUrl : ($requestBaseUrl ?? '');
        if ($assetBase === '') {
            return $value;
        }

        return ArtifactAssetRefs::expand(
            $value,
            $assetBase,
            $artifact->getSlug(),
            $this->assets->hashes($artifact),
            $artifact->getVisibility() === ArtifactVisibility::Link ? $artifact->getLinkToken() : null,
        );
    }

    /** `expandAssets` pour un artefact que `user` peut lire (rendu headless d'un artefact enregistré). */
    public function expandAssetsForUser(User $user, string $idOrSlug, mixed $value, ?string $requestBaseUrl = null): mixed
    {
        return $this->expandAssets($this->requireReadableArtifact($user, $idOrSlug), $value, $requestBaseUrl);
    }

    /** Préfixe https des URL d'assets de l'artefact `slug` (comme `expandAssets`), ou `null`. */
    public function assetUrlPrefix(string $slug, ?string $requestBaseUrl = null): ?string
    {
        $assetBase = $this->assetsBaseUrl !== '' ? $this->assetsBaseUrl : ($requestBaseUrl ?? '');

        return str_starts_with($assetBase, 'https://') ? rtrim($assetBase, '/').'/api/public/artifacts/'.$slug.'/assets/' : null;
    }

    /** Document « wire » d'une version (fichiers @file développés, assets non résolus). */
    public function versionWireDocument(Artifact $artifact, int $version): mixed
    {
        $v = $this->versions->findOneForArtifactVersion($artifact, $version);
        if ($v === null) {
            throw new NotFoundHttpException('Version introuvable.');
        }

        return ArtifactFiles::expand($v->getWireDocument());
    }

    public function publicMeta(string $slug, ?string $linkToken, ?User $user): array
    {
        $full = $this->publicRead($slug, $linkToken, $user);

        return [
            'title' => $full['body']['title'],
            'description' => $full['body']['description'],
            'tags' => $full['body']['tags'],
            'slug' => $full['body']['slug'],
            'updatedAt' => $full['body']['updatedAt'],
            'url' => $this->publicUrl($full['body']['slug'], $linkToken),
        ];
    }

    /**
     * Cartes publiques (vitrine, galerie) : titre, description et catégories d'artefacts publics en ligne,
     * dans l'ordre demandé ; un slug inconnu, privé ou « par lien » est omis.
     *
     * @param list<string> $slugs
     *
     * @return list<array{slug: string, title: string, description: ?string, tags: list<array{name: string, color: string}>}>
     */
    public function publicCards(array $slugs): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique($slugs)), 0, 48) as $slug) {
            if (!\is_string($slug) || !preg_match(self::SLUG_PATTERN, $slug)) {
                continue;
            }
            $artifact = $this->artifacts->findOneBySlug($slug);
            if ($artifact === null || $artifact->getVisibility() !== ArtifactVisibility::Public || $artifact->getLiveVersion() < 1) {
                continue;
            }
            $out[] = ['slug' => $slug, 'title' => $artifact->getTitle(), 'description' => $artifact->getDescription(), 'tags' => $this->publicTags($artifact)];
        }

        return $out;
    }

    /**
     * Artefacts publics en ligne pour le sitemap du site Artefacts : URL publique et date de mise à jour.
     *
     * @return list<array{loc: string, lastmod: string}>
     */
    public function publicSitemap(): array
    {
        return array_map(fn (array $r): array => [
            'loc' => $this->publicUrl($r['slug']),
            'lastmod' => $r['updatedAt']->format('Y-m-d'),
        ], $this->artifacts->findPublicListed());
    }

    /** @return list<array{name: string, color: string}> */
    private function publicTags(Artifact $artifact): array
    {
        return array_map(static fn (array $t) => ['name' => $t['name'], 'color' => $t['color']], $this->tags?->describe($artifact) ?? []);
    }

    public function publicUrl(string $slug, ?string $linkToken = null): string
    {
        $base = rtrim($this->publicBaseUrl, '/');
        // Pas de "/" final : sinon SPA / Caddy + query `?k=` cassent le match router.
        $url = $base.'/'.rawurlencode(ltrim($slug, '/'));
        if ($linkToken !== null && $linkToken !== '') {
            $url .= '?k='.rawurlencode($linkToken);
        }

        return $url;
    }

    /**
     * Ajoute ou remplace un asset binaire de l'artefact (écriture dans le jeu de données requise).
     *
     * @return array{name: string, contentType: string, sizeBytes: int, sha256: string, ref: string}
     */
    public function putAsset(User $user, string $idOrSlug, string $name, string $bytes, ?string $ip = null): array
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        $meta = $this->assets->put($artifact, $name, $bytes);
        $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.asset_put', [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'name' => $name,
            'sizeBytes' => $meta['sizeBytes'],
        ], $ip);

        return $meta + ['ref' => '@asset:'.$name];
    }

    /** @return list<array{name: string, contentType: string, sizeBytes: int, sha256: string, ref: string}> */
    public function listAssets(User $user, string $idOrSlug): array
    {
        $artifact = $this->requireReadableArtifact($user, $idOrSlug);

        return array_map(static fn (array $a): array => $a + ['ref' => '@asset:'.$a['name']], $this->assets->list($artifact));
    }

    public function deleteAsset(User $user, string $idOrSlug, string $name, ?string $ip = null): void
    {
        $artifact = $this->requireWritableArtifact($user, $idOrSlug);
        if (!$this->assets->delete($artifact, $name)) {
            throw new NotFoundHttpException('Asset introuvable.');
        }
        $this->audit->log($artifact->getDataset()->getOwner(), AuditLog::CATEGORY_ARTIFACT, 'artifact.asset_delete', [
            'artifactId' => $artifact->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'name' => $name,
        ], $ip);
    }

    /**
     * Lecture publique d'un asset (mêmes droits que la lecture de l'artefact : public, clé de lien ou membre).
     *
     * @return array{contentType: string, sizeBytes: int, sha256: string, data: string, visibility: string}
     */
    public function readPublicAsset(string $slug, string $name, ?string $linkToken, ?User $user): array
    {
        $artifact = $this->resolveReadableArtifact($slug, $linkToken, $user);
        $asset = $this->assets->read($artifact, $name);
        if ($asset === null) {
            throw new NotFoundHttpException('Asset introuvable.');
        }

        return $asset + ['visibility' => $artifact->getVisibility()->value];
    }

    public function findArtifactEntity(string $idOrSlug): Artifact
    {
        if (Uuid::isValid($idOrSlug)) {
            $artifact = $this->artifacts->find(Uuid::fromString($idOrSlug));
            if ($artifact instanceof Artifact) {
                return $artifact;
            }
        }
        $artifact = $this->artifacts->findOneBySlug($idOrSlug);
        if ($artifact === null) {
            throw new NotFoundHttpException('Artefact introuvable.');
        }

        return $artifact;
    }

    private function requireReadableArtifact(User $user, string $idOrSlug): Artifact
    {
        $artifact = $this->findArtifactEntity($idOrSlug);
        $this->access->assertCanRead($user, $artifact->getDataset());

        return $artifact;
    }

    private function requireWritableArtifact(User $user, string $idOrSlug): Artifact
    {
        $artifact = $this->findArtifactEntity($idOrSlug);
        $this->access->assertCanWrite($user, $artifact->getDataset());

        return $artifact;
    }

    private function requireReadableDataset(User $user, string $datasetId): Dataset
    {
        try {
            $uuid = Uuid::fromString($datasetId);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Jeu de données introuvable.');
        }
        $dataset = $this->datasets->find($uuid);
        if (!$dataset instanceof Dataset) {
            throw new NotFoundHttpException('Jeu de données introuvable.');
        }
        $this->access->assertCanRead($user, $dataset);

        return $dataset;
    }

    private function requireWritableDataset(User $user, string $datasetId): Dataset
    {
        $dataset = $this->requireReadableDataset($user, $datasetId);
        $this->access->assertCanWrite($user, $dataset);

        return $dataset;
    }

    private function parseVisibility(string $value): ArtifactVisibility
    {
        $vis = ArtifactVisibility::tryFrom($value);
        if ($vis === null) {
            throw new BadRequestHttpException('visibility doit être private|link|public.');
        }

        return $vis;
    }

    private function allocateSlug(?string $requested, string $title): string
    {
        if ($requested !== null && $requested !== '') {
            $slug = strtolower(trim($requested));
            if (!preg_match(self::SLUG_PATTERN, $slug)) {
                throw new BadRequestHttpException('slug invalide (^[a-z0-9][a-z0-9-]{2,63}$).');
            }
            if (\in_array($slug, self::RESERVED_SLUGS, true) || $this->artifacts->slugExists($slug)) {
                throw new BadRequestHttpException('slug déjà utilisé.');
            }

            return $slug;
        }

        $base = $this->slugify($title);
        if (!preg_match(self::SLUG_PATTERN, $base)) {
            $base = 'art-'.bin2hex(random_bytes(3));
        }
        $candidate = $base;
        $i = 0;
        while (\in_array($candidate, self::RESERVED_SLUGS, true) || $this->artifacts->slugExists($candidate)) {
            $suffix = substr(bin2hex(random_bytes(2)), 0, 4);
            $candidate = substr($base, 0, 58).'-'.$suffix;
            if (++$i > 20) {
                $candidate = 'art-'.bin2hex(random_bytes(4));
                break;
            }
        }

        return $candidate;
    }

    private function slugify(string $title): string
    {
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title;
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        if (\strlen($s) < 3) {
            $s = 'art-'.$s;
        }

        return substr($s, 0, 64);
    }

    private function newLinkToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param list<array{path: string, message: string}> $errors
     */
    private function formatErrors(array $errors): string
    {
        return implode('; ', array_map(
            static fn (array $e): string => $e['path'].': '.$e['message'],
            array_slice($errors, 0, 5),
        ));
    }

    /** @return array<string, mixed> */
    private function serializeSummary(Artifact $artifact): array
    {
        $url = $this->publicUrl(
            $artifact->getSlug(),
            $artifact->getVisibility() === ArtifactVisibility::Link ? $artifact->getLinkToken() : null,
        );

        return [
            'id' => $artifact->getId()->toRfc4122(),
            'datasetId' => $artifact->getDataset()->getId()->toRfc4122(),
            'slug' => $artifact->getSlug(),
            'title' => $artifact->getTitle(),
            'description' => $artifact->getDescription(),
            'tags' => $this->tags?->describe($artifact) ?? [],
            'visibility' => $artifact->getVisibility()->value,
            'currentVersion' => $artifact->getCurrentVersion(),
            'liveVersion' => $artifact->getLiveVersion(),
            'hasDraft' => $artifact->hasDraft(),
            'concordeVersion' => $artifact->getConcordeVersion(),
            'url' => $url,
            'hasLinkToken' => $artifact->getLinkToken() !== null,
            'createdAt' => $artifact->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $artifact->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string>         $emptyObjects
     *
     * @return array<string, mixed>
     */
    private function serializeDetail(Artifact $artifact, array $document, array $emptyObjects = []): array
    {
        $summary = $this->serializeSummary($artifact);
        $summary['document'] = JsonShape::restore($document, $emptyObjects);
        // Appelé uniquement pour des lecteurs authentifiés du jeu (getForUser / publish / update).
        $summary['collections'] = $this->artifactData->describeCollections($artifact, true);
        $summary['version'] = $artifact->getCurrentVersion();
        if ($artifact->getVisibility() === ArtifactVisibility::Link) {
            $summary['linkToken'] = $artifact->getLinkToken();
        }

        return $summary;
    }
}
