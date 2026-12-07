<?php

namespace App\Tests\Integration;

use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Enum\RequestStatus;
use App\Tutoring\SlotManager;
use App\Tutoring\TutoringException;
use Doctrine\DBAL\Exception\DriverException;

final class SlotManagerTest extends IntegrationTestCase
{
    public function testAnAdminCreatesASlot(): void
    {
        $admin = $this->user('lea.martin', admin: true);
        $slot = $this->service(SlotManager::class)->create($admin, $this->defaultClass(), $this->paris('2026-11-26 17:00'), $this->paris('2026-11-26 18:00'), 'Moho 1.2');

        self::assertNotNull($slot->getId());
        self::assertSame(60, $slot->getDurationMinutes());
        self::assertSame('16:00', $slot->getStartAt()->format('H:i'), 'stored in UTC');
    }

    public function testRules(): void
    {
        $manager = $this->service(SlotManager::class);
        $admin = $this->user('lea.martin', admin: true);
        $student = $this->user('tom.bernard');
        $manager->create($admin, $this->defaultClass(), $this->paris('2026-11-26 17:00'), $this->paris('2026-11-26 18:00'), null);

        $cases = [
            'not admin' => [$student, '2026-11-27 17:00', '2026-11-27 18:00'],
            'in the past' => [$admin, '2026-11-20 17:00', '2026-11-20 18:00'],
            'too short' => [$admin, '2026-11-27 17:00', '2026-11-27 17:15'],
            'too long' => [$admin, '2026-11-27 13:00', '2026-11-27 16:15'],
            'not on a quarter' => [$admin, '2026-11-27 17:10', '2026-11-27 18:10'],
            'overlap' => [$admin, '2026-11-26 17:30', '2026-11-26 18:30'],
        ];
        foreach ($cases as $name => [$who, $start, $end]) {
            try {
                $manager->create($who, $this->defaultClass(), $this->paris($start), $this->paris($end), null);
                self::fail("Expected a refusal: $name");
            } catch (TutoringException) {
                $this->addToAssertionCount(1);
            }
        }

        // Back to back is fine: [17:00, 18:00) then [18:00, 19:00).
        self::assertNotNull($manager->create($admin, $this->defaultClass(), $this->paris('2026-11-26 18:00'), $this->paris('2026-11-26 19:00'), null)->getId());
    }

    public function testClassAdminsManageOnlyTheirClasses(): void
    {
        $manager = $this->service(SlotManager::class);
        $fisa3a = $this->schoolClass('FISA3A');
        $archived = $this->schoolClass('FISA3B', archived: true);
        $nina = $this->user('nina.prigent', adminOf: [$this->defaultClass()]);

        $slot = $manager->create($nina, $this->defaultClass(), $this->paris('2026-11-26 17:00'), $this->paris('2026-11-26 18:00'), null);
        self::assertSame($this->defaultClass(), $slot->getSchoolClass());
        // The same time in another class is no overlap.
        $school = $this->user('lea.martin', admin: true);
        self::assertNotNull($manager->create($school, $fisa3a, $this->paris('2026-11-26 17:00'), $this->paris('2026-11-26 18:00'), null)->getId());

        foreach (['class of someone else' => $fisa3a, 'archived class' => $archived] as $name => $class) {
            try {
                $manager->create('archived class' === $name ? $school : $nina, $class, $this->paris('2026-11-27 17:00'), $this->paris('2026-11-27 18:00'), null);
                self::fail("Expected a refusal: $name");
            } catch (TutoringException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(TutoringException::class);
        $manager->cancel($nina, $this->em->getRepository(TutoringSlot::class)->findOneBy(['schoolClass' => $fisa3a]));
    }

    public function testTheDatabaseItselfRefusesOverlappingSlots(): void
    {
        $this->slot('2026-11-26 17:00');
        // Bypass the service on purpose: the EXCLUDE constraint must still say no.
        $this->em->persist(new TutoringSlot($this->defaultClass(), $this->paris('2026-11-26 17:30')->setTimezone(new \DateTimeZone('UTC')), $this->paris('2026-11-26 18:30')->setTimezone(new \DateTimeZone('UTC'))));

        try {
            $this->em->flush();
            self::fail('The database accepted overlapping slots.');
        } catch (DriverException $e) {
            self::assertSame('23P01', $e->getSQLState());
        }
    }

    public function testChangingTheRoomWarnsThePeopleOfAcceptedSessions(): void
    {
        $c = $this->subject('Langage C');
        $admin = $this->user('lea.martin', admin: true);
        $tutor = $this->user('yanis.morel', teaches: [$c]);
        $slot = $this->slot('2026-11-26 17:00');
        $accepted = new TutoringRequest($slot, $c, $this->user('tom.bernard'), $tutor, 'Pointeurs');
        $accepted->accept(new \DateTimeImmutable(), null);
        $elsewhere = new TutoringRequest($slot, $c, $this->user('ines.garnier'), $tutor, 'Malloc');
        $elsewhere->accept(new \DateTimeImmutable(), 'Foyer'); // own place: not concerned
        $this->em->persist($accepted);
        $this->em->persist($elsewhere);
        $this->em->flush();

        $this->service(SlotManager::class)->updateRoom($admin, $slot, 'Moho 1.6');

        self::assertSame('Moho 1.6', $slot->getRoom());
        self::assertEmailCount(2); // tutee and tutor of the session held in the slot room
    }

    public function testCancellingASlotCancelsItsRequestsAndWarnsEveryone(): void
    {
        $c = $this->subject('Langage C');
        $admin = $this->user('lea.martin', admin: true);
        $tutor = $this->user('yanis.morel', teaches: [$c]);
        $tutee = $this->user('tom.bernard');
        $slot = $this->slot('2026-11-26 17:00');
        $request = new TutoringRequest($slot, $c, $tutee, $tutor, 'Pointeurs');
        $this->em->persist($request);
        $this->em->flush();

        $count = $this->service(SlotManager::class)->cancel($admin, $slot);

        self::assertSame(1, $count);
        self::assertTrue($slot->isCancelled());
        self::assertSame(RequestStatus::Cancelled, $request->getStatus());
        self::assertSame('admin', $request->getCancelledBy());
        self::assertEmailCount(2); // tutee and tutor
        // A cancelled slot frees the time range.
        self::assertNotNull($this->service(SlotManager::class)->create($admin, $this->defaultClass(), $this->paris('2026-11-26 17:00'), $this->paris('2026-11-26 18:00'), null)->getId());
    }
}
