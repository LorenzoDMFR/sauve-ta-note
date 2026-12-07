<?php

namespace App\School;

use App\Entity\SchoolClass;
use App\Entity\User;
use App\Repository\SchoolClassRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Which class the connected person is looking at. A student only ever sees
 * their own class. Admins can switch between the classes they manage
 * (school admins: every class); the choice is kept in the session.
 */
final class ClassContext
{
    private const SESSION_KEY = 'current_class';

    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly SchoolClassRepository $classes,
    ) {
    }

    /**
     * Classes this person can open: their own class and the ones they manage.
     *
     * @return list<SchoolClass>
     */
    public function available(?User $user = null): array
    {
        $user ??= $this->user();
        if (null === $user) {
            return [];
        }
        if ($user->isAdmin()) {
            return $this->classes->findAllOrdered();
        }
        $list = null !== $user->getSchoolClass() ? [$user->getSchoolClass()] : [];
        foreach ($user->getAdministeredClasses() as $schoolClass) {
            if (!in_array($schoolClass, $list, true)) {
                $list[] = $schoolClass;
            }
        }

        return $list;
    }

    /**
     * Classes this person manages in the admin area (every class for a school admin).
     *
     * @return list<SchoolClass>
     */
    public function managed(?User $user = null): array
    {
        $user ??= $this->user();
        if (null === $user) {
            return [];
        }

        return $user->isAdmin() ? $this->classes->findAllOrdered() : array_values($user->getAdministeredClasses()->toArray());
    }

    /** The class shown on the pages: the one picked in the class menu, else the person's own class. */
    public function current(): ?SchoolClass
    {
        $user = $this->user();
        if (null === $user) {
            return null;
        }
        $available = $this->available($user);
        $chosen = $this->requests->getSession()->get(self::SESSION_KEY);
        foreach ($available as $schoolClass) {
            if ($schoolClass->getId() === $chosen) {
                return $schoolClass;
            }
        }
        if (null !== $user->getSchoolClass()) {
            return $user->getSchoolClass();
        }
        foreach ($available as $schoolClass) {
            if (!$schoolClass->isArchived()) {
                return $schoolClass;
            }
        }

        return $available[0] ?? null;
    }

    /** @return bool false when this person cannot open that class */
    public function select(SchoolClass $schoolClass): bool
    {
        if (!in_array($schoolClass, $this->available(), true)) {
            return false;
        }
        $this->requests->getSession()->set(self::SESSION_KEY, $schoolClass->getId());

        return true;
    }

    private function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
