<?php

namespace App\Repository;

use App\Entity\TutoringSlot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TutoringSlot> */
class TutoringSlotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TutoringSlot::class);
    }

    /** @return list<TutoringSlot> active slots that intersect [from, to) */
    public function findActiveBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startAt < :to')
            ->andWhere('s.endAt > :from')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function existsOverlapping(\DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        return [] !== $this->findActiveBetween($start, $end);
    }

    /** @return list<TutoringSlot> */
    public function findUpcoming(\DateTimeImmutable $now, int $limit = 50): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.endAt > :now')
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findNextOpen(\DateTimeImmutable $now): ?TutoringSlot
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startAt > :now')
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
