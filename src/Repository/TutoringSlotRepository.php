<?php

namespace App\Repository;

use App\Entity\SchoolClass;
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

    /** @return list<TutoringSlot> active slots of the class that intersect [from, to) */
    public function findActiveBetween(SchoolClass $schoolClass, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.schoolClass = :class')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startAt < :to')
            ->andWhere('s.endAt > :from')
            ->setParameter('class', $schoolClass)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function existsOverlapping(SchoolClass $schoolClass, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        return [] !== $this->findActiveBetween($schoolClass, $start, $end);
    }

    /**
     * @param SchoolClass|list<SchoolClass>|null $classes one class, several, or null for every class
     *
     * @return list<TutoringSlot>
     */
    public function findUpcoming(SchoolClass|array|null $classes, \DateTimeImmutable $now, int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('s')
            ->join('s.schoolClass', 'c')->addSelect('c')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.endAt > :now')
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->setMaxResults($limit);
        if (null !== $classes) {
            $qb->andWhere('s.schoolClass IN (:classes)')->setParameter('classes', is_array($classes) ? $classes : [$classes]);
        }

        return $qb->getQuery()->getResult();
    }

    public function findNextOpen(SchoolClass $schoolClass, \DateTimeImmutable $now): ?TutoringSlot
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.schoolClass = :class')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startAt > :now')
            ->setParameter('class', $schoolClass)
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
