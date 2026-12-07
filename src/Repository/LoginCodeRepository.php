<?php

namespace App\Repository;

use App\Entity\LoginCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LoginCode> */
class LoginCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LoginCode::class);
    }

    /** @return list<LoginCode> the most recent codes that can still be used */
    public function findUsable(string $email, \DateTimeImmutable $now, int $limit): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.email = :email')
            ->andWhere('c.usedAt IS NULL')
            ->andWhere('c.expiresAt > :now')
            ->andWhere('c.attempts < :max')
            ->setParameter('email', $email)
            ->setParameter('now', $now)
            ->setParameter('max', LoginCode::MAX_ATTEMPTS)
            ->orderBy('c.createdAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findLatestUnused(string $email): ?LoginCode
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.email = :email')
            ->andWhere('c.usedAt IS NULL')
            ->setParameter('email', $email)
            ->orderBy('c.createdAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Burns every unused code of this address (a new code replaces the old ones). */
    public function invalidateFor(string $email, \DateTimeImmutable $now): void
    {
        $this->createQueryBuilder('c')
            ->update()
            ->set('c.usedAt', ':now')
            ->andWhere('c.email = :email')
            ->andWhere('c.usedAt IS NULL')
            ->setParameter('now', $now)
            ->setParameter('email', $email)
            ->getQuery()
            ->execute();
    }

    public function purgeCreatedBefore(\DateTimeImmutable $limit): int
    {
        return $this->createQueryBuilder('c')
            ->delete()
            ->andWhere('c.createdAt < :limit')
            ->setParameter('limit', $limit)
            ->getQuery()
            ->execute();
    }
}
