<?php

namespace App\Repository;

use App\Entity\AllowedEmail;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AllowedEmail> */
class AllowedEmailRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AllowedEmail::class);
    }

    public function findOneByEmail(string $email): ?AllowedEmail
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }

    public function contains(string $email): bool
    {
        return null !== $this->findOneByEmail($email);
    }
}
