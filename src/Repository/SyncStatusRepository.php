<?php

namespace App\Repository;

use App\Entity\SyncStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SyncStatus> */
class SyncStatusRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SyncStatus::class);
    }

    /** Returns the single status row, created on first use. */
    public function get(): SyncStatus
    {
        $status = $this->find(SyncStatus::ID);
        if (null === $status) {
            $status = new SyncStatus();
            $this->getEntityManager()->persist($status);
        }

        return $status;
    }
}
