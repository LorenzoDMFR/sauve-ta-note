<?php

namespace App\Tests\Integration;

use App\Entity\AllowedEmail;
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

    protected function user(string $local, bool $admin = false, int $seats = 1, array $teaches = []): User
    {
        $email = $local.'@isen-ouest.yncrea.fr';
        $this->em->persist(new AllowedEmail($email));
        $user = (new User($email))->setIsAdmin($admin)->setOnboarded(true)->setSeatsPerSlot($seats);
        foreach ($teaches as $subject) {
            $user->addTutorSubject($subject);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function subject(string $name): Subject
    {
        $subject = new Subject($name);
        $this->em->persist($subject);
        $this->em->flush();

        return $subject;
    }

    /** A slot given in school time (Paris), e.g. "2026-11-26 17:00". */
    protected function slot(string $start, int $minutes = 60, ?User $admin = null, bool $fromEvent = false): TutoringSlot
    {
        $startAt = new \DateTimeImmutable($start, new \DateTimeZone('Europe/Paris'));
        $slot = (new TutoringSlot($startAt->setTimezone(new \DateTimeZone('UTC')), $startAt->modify("+$minutes minutes")->setTimezone(new \DateTimeZone('UTC')), 'Moho 1.2', $admin))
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
