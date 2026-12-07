<?php

namespace App\Repository;

use App\Entity\SchoolClass;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SchoolClass> */
class SchoolClassRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SchoolClass::class);
    }

    /** @return list<SchoolClass> current classes first (newest year), then archived ones, by name */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('c')
            ->orderBy('c.isArchived', 'ASC')
            ->addOrderBy('c.schoolYear', 'DESC')
            ->addOrderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** "FISA3C 2026-2027" (or "fisa3c 2026-2027") gives that class. */
    public function findOneByLabel(string $label): ?SchoolClass
    {
        if (1 !== preg_match('/^\s*(.+?)\s+(\d{4}-\d{4})\s*$/', $label, $m)) {
            return null;
        }

        return $this->findOneBy(['name' => mb_strtoupper($m[1]), 'schoolYear' => $m[2]]);
    }

    /** @return list<SchoolClass> classes whose timetable must be read */
    public function findWithFeed(): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.isArchived = false')
            ->andWhere('c.planningIcsUrl IS NOT NULL')
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
