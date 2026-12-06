<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Artifact;
use App\Entity\ArtifactMessage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<ArtifactMessage>
 */
class ArtifactMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArtifactMessage::class);
    }

    public function countUnread(Artifact $artifact): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.artifact = :artifact')
            ->andWhere('m.readAt IS NULL')
            ->setParameter('artifact', $artifact)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countAll(Artifact $artifact): int
    {
        return $this->count(['artifact' => $artifact]);
    }

    /**
     * Messages récents d'abord.
     *
     * @return list<ArtifactMessage>
     */
    public function listFor(Artifact $artifact, bool $unreadOnly, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.artifact = :artifact')
            ->setParameter('artifact', $artifact)
            ->orderBy('m.createdAt', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);
        if ($unreadOnly) {
            $qb->andWhere('m.readAt IS NULL');
        }

        /** @var list<ArtifactMessage> */
        return $qb->getQuery()->getResult();
    }

    public function findForArtifact(Artifact $artifact, string $id): ?ArtifactMessage
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->findOneBy(['artifact' => $artifact, 'id' => Uuid::fromString($id)]);
    }
}
