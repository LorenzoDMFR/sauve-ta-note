<?php

namespace App\Repository;

use App\Entity\SchoolClass;
use App\Entity\Subject;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Subject> */
class SubjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Subject::class);
    }

    /** @return list<Subject> active subjects of the class, by name */
    public function findActive(?SchoolClass $schoolClass): array
    {
        if (null === $schoolClass) {
            return [];
        }

        return $this->findBy(['schoolClass' => $schoolClass, 'isActive' => true], ['name' => 'ASC']);
    }

    /**
     * @param list<SchoolClass> $classes
     *
     * @return list<Subject> active subjects of these classes, by class then name
     */
    public function findActiveIn(array $classes): array
    {
        if ([] === $classes) {
            return [];
        }

        return $this->createQueryBuilder('s')
            ->join('s.schoolClass', 'c')->addSelect('c')
            ->andWhere('s.schoolClass IN (:classes)')
            ->andWhere('s.isActive = true')
            ->setParameter('classes', $classes)
            ->orderBy('c.name', 'ASC')
            ->addOrderBy('s.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
