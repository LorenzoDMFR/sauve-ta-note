<?php

namespace App\Repository;

use App\Entity\CalendarEvent;
use App\Entity\SchoolClass;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CalendarEvent> */
class CalendarEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CalendarEvent::class);
    }

    /** @return list<CalendarEvent> events of the class that intersect [from, to) */
    public function findBetween(SchoolClass $schoolClass, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.schoolClass = :class')
            ->andWhere('e.startAt < :to')
            ->andWhere('e.endAt > :from')
            ->setParameter('class', $schoolClass)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('e.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function deleteForClass(SchoolClass $schoolClass): int
    {
        return $this->createQueryBuilder('e')->delete()->andWhere('e.schoolClass = :class')->setParameter('class', $schoolClass)->getQuery()->execute();
    }
}
