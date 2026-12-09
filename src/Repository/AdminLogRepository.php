<?php

namespace App\Repository;

use App\Entity\AdminLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AdminLog> */
class AdminLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AdminLog::class);
    }

    public function purgeOlderThan(\DateTimeImmutable $limit): int
    {
        return $this->createQueryBuilder('l')->delete()->andWhere('l.createdAt < :limit')->setParameter('limit', $limit)->getQuery()->execute();
    }
}
