<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Artifact;
use App\Entity\ArtifactStatDay;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<ArtifactStatDay>
 */
class ArtifactStatDayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArtifactStatDay::class);
    }

    /**
     * Ajoute 1 au compteur (artefact, jour, métrique, valeur) en une requête (upsert PostgreSQL : deux visites
     * simultanées ne se perdent pas).
     *
     * Avec `$maxValues` : si la valeur n'existe pas encore ce jour-là pour cette métrique et que `$maxValues`
     * valeurs distinctes (hors `$overflow`) y sont déjà, le comptage va dans la valeur `$overflow`.
     */
    public function increment(Artifact $artifact, \DateTimeImmutable $day, string $metric, string $value, ?int $maxValues = null, string $overflow = 'autre'): void
    {
        $params = [
            'id' => Uuid::v7()->toRfc4122(),
            'artifact' => $artifact->getId()->toRfc4122(),
            'day' => $day->format('Y-m-d'),
            'metric' => $metric,
            'value' => $value,
        ];
        $valueSql = ':value';
        if ($maxValues !== null && $value !== $overflow) {
            // Valeur gardée si déjà comptée ce jour-là, ou s'il reste de la place ; sinon « autre ».
            $valueSql = <<<'SQL'
                CASE WHEN EXISTS (
                        SELECT 1 FROM artifact_stat_days s
                        WHERE s.artifact_id = :artifact AND s.day = :day AND s.metric = :metric AND s.value = :value
                    ) OR (
                        SELECT COUNT(*) FROM artifact_stat_days s
                        WHERE s.artifact_id = :artifact AND s.day = :day AND s.metric = :metric AND s.value <> :overflow
                    ) < :max
                THEN CAST(:value AS VARCHAR) ELSE CAST(:overflow AS VARCHAR) END
                SQL;
            $params['overflow'] = $overflow;
            $params['max'] = $maxValues;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO artifact_stat_days (id, artifact_id, day, metric, value, count) '
            .'VALUES (:id, :artifact, :day, :metric, '.$valueSql.', 1) '
            .'ON CONFLICT (artifact_id, day, metric, value) DO UPDATE SET count = artifact_stat_days.count + 1',
            $params,
        );
    }

    /**
     * Comptages de la période [from, to] (jours UTC inclus), par jour, métrique et valeur.
     *
     * @return list<array{day: string, metric: string, value: string, count: int}>
     */
    public function rowsBetween(Artifact $artifact, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT day, metric, value, count FROM artifact_stat_days '
            .'WHERE artifact_id = :artifact AND day >= :from AND day <= :to ORDER BY day, metric, value',
            [
                'artifact' => $artifact->getId()->toRfc4122(),
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
            ],
        );

        return array_map(static fn (array $r): array => [
            'day' => substr((string) $r['day'], 0, 10),
            'metric' => (string) $r['metric'],
            'value' => (string) $r['value'],
            'count' => (int) $r['count'],
        ], $rows);
    }
}
