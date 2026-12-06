<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ArtifactStatDayRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Compteur agrégé d'un artefact pour un jour (UTC) : statistiques d'usage anonymes envoyées par le viewer.
 *
 * Une ligne par (artefact, jour, métrique, valeur), incrémentée sur place (upsert SQL, voir
 * {@see ArtifactStatDayRepository::increment()}). Aucun identifiant de visiteur, aucune IP, aucun user-agent :
 * seulement des comptages.
 *
 * Métriques : `open` (valeur vide), `device` (mobile | desktop), `ref` (hôte du référent ou `direct`),
 * `time` (tranche de durée, {@see \App\Service\ArtifactStatsService::TIME_BUCKETS}), `track:<nom>` (valeur atteinte).
 */
#[ORM\Entity(repositoryClass: ArtifactStatDayRepository::class)]
#[ORM\Table(name: 'artifact_stat_days')]
#[ORM\UniqueConstraint(name: 'uniq_artifact_stat_day', columns: ['artifact_id', 'day', 'metric', 'value'])]
class ArtifactStatDay
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Artifact::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Artifact $artifact;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(length: 40)]
    private string $metric;

    #[ORM\Column(length: 64)]
    private string $value;

    #[ORM\Column]
    private int $count = 0;

    public function __construct(Artifact $artifact, \DateTimeImmutable $day, string $metric, string $value)
    {
        $this->id = Uuid::v7();
        $this->artifact = $artifact;
        $this->day = $day;
        $this->metric = $metric;
        $this->value = $value;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getArtifact(): Artifact
    {
        return $this->artifact;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getMetric(): string
    {
        return $this->metric;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getCount(): int
    {
        return $this->count;
    }
}
