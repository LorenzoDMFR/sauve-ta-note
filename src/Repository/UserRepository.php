<?php

namespace App\Repository;

use App\Entity\SchoolClass;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<User> */
class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }

    /** @return list<User> */
    /** @return list<User> active school admins */
    public function findAdmins(): array
    {
        return $this->findBy(['isAdmin' => true, 'isActive' => true]);
    }

    /**
     * Who to warn about a class (timetable problems, conflicts): its class
     * admins, or the school admins when the class has none.
     *
     * @return list<User>
     */
    public function findAdminsOf(SchoolClass $schoolClass): array
    {
        $admins = array_values(array_filter($schoolClass->getAdmins()->toArray(), static fn (User $u): bool => $u->isActive()));

        return [] !== $admins ? $admins : $this->findAdmins();
    }
}
