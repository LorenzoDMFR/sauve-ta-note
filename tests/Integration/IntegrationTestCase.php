<?php

namespace App\Tests\Integration;

use App\Entity\AllowedEmail;
use App\Entity\SchoolClass;
use App\Entity\Subject;
use App\Entity\TutoringSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Real PostgreSQL test database. Each test runs inside a transaction that is
 * rolled back at the end (dama/doctrine-test-bundle), so tests never see each other.
 * Time is frozen on Tuesday 24/11/2026 at 10:00 UTC.
 */
abstract class IntegrationTestCase extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected const NOW = '2026-11-24 10:00:00 UTC';

    protected EntityManagerInterface $em;

    private ?SchoolClass $defaultClass = null;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(self::NOW);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @template T of object @param class-string<T> $id @return T */
    protected function service(string $id): object
    {
        return self::getContainer()->get($id);
    }

    /** The class most tests happen in ("FISA3C 2026-2027"), created on first use. */
    protected function defaultClass(): SchoolClass
    {
        return $this->defaultClass ??= $this->schoolClass('FISA3C');
    }

    protected function schoolClass(string $name, bool $archived = false): SchoolClass
    {
        $schoolClass = (new SchoolClass($name, '2026-2027'))->setIsArchived($archived)
            ->setPlanningIcsUrl('file://'.dirname(__DIR__).'/Fixtures/planning_sample.ics');
        $this->em->persist($schoolClass);
        $this->em->flush();

        return $schoolClass;
    }

    /**
     * A student of a class (the default class unless told otherwise).
     * $admin = school admin; $adminOf = classes this person administers.
     *
     * @param list<\App\Entity\Subject>     $teaches
     * @param list<SchoolClass>              $adminOf
     */
    protected function user(string $local, bool $admin = false, int $seats = 1, array $teaches = [], ?SchoolClass $class = null, array $adminOf = []): User
    {
        $email = $local.'@isen-ouest.yncrea.fr';
        $class ??= $this->defaultClass();
        $this->em->persist(new AllowedEmail($email, $class));
        $user = (new User($email))->setIsAdmin($admin)->setOnboarded(true)->setSeatsPerSlot($seats)->moveToClass($class);
        foreach ($adminOf as $administered) {
            $user->addAdministeredClass($administered);
        }
        foreach ($teaches as $subject) {
            $user->addTutorSubject($subject);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function subject(string $name, ?SchoolClass $class = null): Subject
    {
        $subject = new Subject($name, $class ?? $this->defaultClass());
        $this->em->persist($subject);
        $this->em->flush();

        return $subject;
    }

    /** A slot given in school time (Paris), e.g. "2026-11-26 17:00". */
    protected function slot(string $start, int $minutes = 60, ?User $admin = null, bool $fromEvent = false, ?SchoolClass $class = null): TutoringSlot
    {
        $startAt = new \DateTimeImmutable($start, new \DateTimeZone('Europe/Paris'));
        $slot = (new TutoringSlot($class ?? $this->defaultClass(), $startAt->setTimezone(new \DateTimeZone('UTC')), $startAt->modify("+$minutes minutes")->setTimezone(new \DateTimeZone('UTC')), 'Moho 1.2', $admin))
            ->setFromEvent($fromEvent);
        $this->em->persist($slot);
        $this->em->flush();

        return $slot;
    }

    protected function paris(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Paris'));
    }
}
