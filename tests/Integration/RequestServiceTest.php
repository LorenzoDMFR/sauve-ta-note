<?php

namespace App\Tests\Integration;

use App\Enum\RequestStatus;
use App\Tutoring\RequestService;
use App\Tutoring\TutorFinder;
use App\Tutoring\TutoringException;

final class RequestServiceTest extends IntegrationTestCase
{
    private function service_(): RequestService
    {
        return $this->service(RequestService::class);
    }

    public function testCreateSendsAnEmailToTheTutor(): void
    {
        $c = $this->subject('Langage C');
        $tutor = $this->user('lea.martin', teaches: [$c]);
        $tutee = $this->user('tom.bernard');
        $slot = $this->slot('2026-11-25 17:00');

        $request = $this->service_()->create($tutee, $slot, $c, $tutor, 'Je bloque sur les pointeurs.');

        self::assertSame(RequestStatus::Pending, $request->getStatus());
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', 'lea.martin@isen-ouest.yncrea.fr');
    }

    public function testOneActiveRequestPerSlotAndOtherRules(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $yanis = $this->user('yanis.morel', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $slot = $this->slot('2026-11-25 17:00');
        $service = $this->service_();
        $service->create($tom, $slot, $c, $lea, 'Pointeurs');

        $refused = [
            'second active request on the same slot' => fn () => $service->create($tom, $slot, $c, $yanis, 'Encore'),
            'tutor does not teach the subject' => fn () => $service->create($tom, $this->slot('2026-11-27 17:00'), $maths, $lea, 'Maths'),
            'own tutor' => fn () => $service->create($lea, $this->slot('2026-11-30 17:00'), $c, $lea, 'Moi'),
            'empty message' => fn () => $service->create($tom, $this->slot('2026-12-01 17:00'), $c, $yanis, '   '),
            'less than 2 hours before' => fn () => $service->create($tom, $this->slot('2026-11-24 12:30'), $c, $yanis, 'Vite'),
        ];
        foreach ($refused as $name => $attempt) {
            try {
                $attempt();
                self::fail("Expected a refusal: $name");
            } catch (TutoringException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTutoringStaysInsideAClass(): void
    {
        $fisa3a = $this->schoolClass('FISA3A');
        $archived = $this->schoolClass('FISA2C', archived: true);
        $cInC = $this->subject('Langage C');
        $cInA = $this->subject('Langage C', $fisa3a);
        $cOld = $this->subject('Langage C', $archived);
        $lea = $this->user('lea.martin', teaches: [$cInC]);
        $lucas = $this->user('lucas.henry', teaches: [$cInA], class: $fisa3a);
        $tom = $this->user('tom.bernard');
        $old = $this->user('ancien.eleve', class: $archived);
        $oldTutor = $this->user('ancien.tuteur', teaches: [$cOld], class: $archived);
        $service = $this->service_();

        // Lea teaches Langage C, but in FISA3C: she never appears on a FISA3A slot.
        $slotInA = $this->slot('2026-11-25 17:00', class: $fisa3a);
        self::assertSame([$lucas], array_column($this->service(TutorFinder::class)->tutorsFor($slotInA, $cInA), 'tutor'));

        $refused = [
            'tutee of another class' => fn () => $service->create($tom, $slotInA, $cInA, $lucas, 'Aide'),
            'subject of another class' => fn () => $service->create($tom, $this->slot('2026-11-26 17:00'), $cInA, $lea, 'Aide'),
            'tutor of another class' => fn () => $service->create($tom, $this->slot('2026-11-27 17:00'), $cInC, $lucas, 'Aide'),
            'archived class' => fn () => $service->create($old, $this->slot('2026-11-30 17:00', class: $archived), $cOld, $oldTutor, 'Aide'),
        ];
        foreach ($refused as $name => $attempt) {
            try {
                $attempt();
                self::fail("Expected a refusal: $name");
            } catch (TutoringException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCapacityIsRespectedAndTheLastPendingRequestsAreAutoDeclined(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', seats: 2, teaches: [$c]);
        $slot = $this->slot('2026-11-25 17:00');
        $service = $this->service_();
        $requests = [];
        foreach (['tom.bernard', 'ines.garnier', 'paul.guerin'] as $local) {
            $requests[] = $service->create($this->user($local), $slot, $c, $lea, 'Aide');
        }

        $service->accept($requests[0], $lea, 'Foyer');
        self::assertSame(RequestStatus::Pending, $requests[2]->getStatus(), 'one seat left: others stay pending');
        $service->accept($requests[1], $lea);

        self::assertSame(RequestStatus::Accepted, $requests[1]->getStatus());
        self::assertSame(RequestStatus::Declined, $requests[2]->getStatus(), 'full: the last one is declined');
        self::assertSame('Plus de place sur ce créneau.', $requests[2]->getReason());
        self::assertSame('Foyer', $requests[0]->getEffectivePlace());
        self::assertSame('Moho 1.2', $requests[1]->getEffectivePlace());

        // The finder now shows Léa as full.
        $rows = $this->service(TutorFinder::class)->tutorsFor($slot, $c);
        self::assertSame(0, $rows[0]['seatsLeft']);
    }

    public function testNobodyIsTutorAndTuteeOnTheSameSlot(): void
    {
        $c = $this->subject('Langage C');
        $phys = $this->subject('Physique');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $sarah = $this->user('sarah.kerboul', teaches: [$phys]);
        $tom = $this->user('tom.bernard');
        $slot = $this->slot('2026-11-25 17:00');
        $service = $this->service_();

        // Léa asks for help in physics on this slot...
        $service->create($lea, $slot, $phys, $sarah, 'Mécanique');
        // ...so she no longer appears as a C tutor on it.
        self::assertSame([], $this->service(TutorFinder::class)->tutorsFor($slot, $c, $tom));
        $this->expectException(TutoringException::class);
        $service->create($tom, $slot, $c, $lea, 'Pointeurs');
    }

    public function testATutorWithPendingRequestsCannotBecomeATuteeOnTheSameSlot(): void
    {
        $c = $this->subject('Langage C');
        $phys = $this->subject('Physique');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $sarah = $this->user('sarah.kerboul', teaches: [$phys]);
        $slot = $this->slot('2026-11-25 17:00');
        $service = $this->service_();
        $service->create($this->user('tom.bernard'), $slot, $c, $lea, 'Pointeurs');

        $this->expectException(TutoringException::class);
        $service->create($lea, $slot, $phys, $sarah, 'Mécanique');
    }

    public function testSuspendedAccountsCannotRequest(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard')->setIsActive(false);
        $this->em->flush();

        $this->expectException(TutoringException::class);
        $this->service_()->create($tom, $this->slot('2026-11-25 17:00'), $c, $lea, 'Aide');
    }

    public function testCancelAndExpire(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $service = $this->service_();

        $soon = $service->create($tom, $this->slot('2026-11-24 13:30'), $c, $lea, 'Avant midi');
        $later = $service->create($ines, $this->slot('2026-11-26 17:00'), $c, $lea, 'Jeudi');

        // A pending request can be cancelled by the tutee, not by the tutor ("Refuser" instead).
        try {
            $service->cancel($later, $lea);
            self::fail('The tutor cannot cancel a pending request.');
        } catch (TutoringException) {
        }
        $service->cancel($later, $ines, 'Finalement non');
        self::assertSame(RequestStatus::Cancelled, $later->getStatus());

        // 1 hour before the slot, unanswered requests expire.
        self::mockTime('2026-11-24 11:45:00 UTC'); // 12:45 in Paris, slot at 13:30
        self::assertSame(1, $service->expireOverdue());
        self::assertSame(RequestStatus::Expired, $soon->getStatus());
    }

    public function testFinishedSessionsBecomeDone(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $request = $this->service_()->create($this->user('tom.bernard'), $this->slot('2026-11-25 17:00'), $c, $lea, 'Aide');
        $this->service_()->accept($request, $lea);

        self::mockTime('2026-11-25 20:00:00 UTC');
        self::assertSame(1, $this->service_()->completeEnded());
        $this->em->refresh($request);
        self::assertSame(RequestStatus::Done, $request->getStatus());
    }
}
