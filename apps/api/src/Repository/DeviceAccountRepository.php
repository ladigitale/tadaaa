<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DeviceAccount;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeviceAccount>
 */
class DeviceAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeviceAccount::class);
    }

    public function findForUser(User $user, string $provider): ?DeviceAccount
    {
        return $this->findOneBy(['user' => $user, 'provider' => $provider]);
    }

    public function save(DeviceAccount $account): void
    {
        $this->getEntityManager()->persist($account);
        $this->getEntityManager()->flush();
    }

    public function remove(DeviceAccount $account): void
    {
        $this->getEntityManager()->remove($account);
        $this->getEntityManager()->flush();
    }
}
