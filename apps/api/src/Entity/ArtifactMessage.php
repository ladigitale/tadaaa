<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ArtifactMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Message laissé par un visiteur à l'auteur·e d'un artefact (`data.messages.enabled`).
 *
 * Texte et contact sont libres (donnée non fiable, jamais interprétée) ; ni IP ni identifiant de visiteur.
 * Conservé jusqu'à sa suppression par un membre du jeu de l'artefact (ou avec l'artefact).
 */
#[ORM\Entity(repositoryClass: ArtifactMessageRepository::class)]
#[ORM\Table(name: 'artifact_messages')]
#[ORM\Index(name: 'idx_artifact_message_created', columns: ['artifact_id', 'created_at'])]
class ArtifactMessage
{
    public const MAX_TEXT = 1000;
    public const MAX_CONTACT = 120;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Artifact::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Artifact $artifact;

    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    #[ORM\Column(length: self::MAX_CONTACT, nullable: true)]
    private ?string $contact;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    public function __construct(Artifact $artifact, string $text, ?string $contact)
    {
        $this->id = Uuid::v7();
        $this->artifact = $artifact;
        $this->text = $text;
        $this->contact = $contact;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getArtifact(): Artifact
    {
        return $this->artifact;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getContact(): ?string
    {
        return $this->contact;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function setRead(bool $read): static
    {
        if (!$read) {
            $this->readAt = null;
        } elseif ($this->readAt === null) {
            $this->readAt = new \DateTimeImmutable();
        }

        return $this;
    }
}
