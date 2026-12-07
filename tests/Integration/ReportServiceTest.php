<?php

namespace App\Tests\Integration;

use App\Enum\RequestStatus;
use App\Report\ReportException;
use App\Report\ReportService;
use App\Repository\TutoringRequestRepository;

final class ReportServiceTest extends ReportTestCase
{
    public function testTheTutorFillsTheReportOnceTheSessionIsOver(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $pointeurs = $this->notion($c, 'Pointeurs');
        $session = $this->session($this->slot('2026-11-23 17:00', 90), $c, $tom, $lea);
        $requests = $this->service(TutoringRequestRepository::class);
        self::assertSame(1, $requests->countReportsToFill($lea, $this->paris('2026-11-24 11:00')));

        $report = $this->service(ReportService::class)->save($lea, $session, false, 75, [$pointeurs, $pointeurs], ' Bloquait sur * et & ', 'Ok');

        self::assertSame(75, $report->getCountedMinutes());
        self::assertCount(1, $report->getNotions(), 'a notion counts once');
        self::assertSame('Bloquait sur * et &', $report->getBefore());
        self::assertSame(RequestStatus::Done, $session->getStatus(), 'no need to wait for the cron');
        self::assertSame(0, $requests->countReportsToFill($lea, $this->paris('2026-11-24 11:00')));
    }

    public function testRulesOfAReport(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $pointeurs = $this->notion($c, 'Pointeurs');
        $integrales = $this->notion($maths, 'Intégrales');
        $old = $this->notion($c, 'Ancienne notion', archived: true);
        $past = $this->session($this->slot('2026-11-23 17:00'), $c, $tom, $lea);
        $future = $this->session($this->slot('2026-11-26 17:00'), $c, $tom, $lea);
        $service = $this->service(ReportService::class);

        $cases = [
            'not the tutor' => fn () => $service->save($tom, $past, false, 60, [$pointeurs], null, null),
            'session not over' => fn () => $service->save($lea, $future, false, 60, [$pointeurs], null, null),
            'no notion' => fn () => $service->save($lea, $past, false, 60, [], null, null),
            'other subject' => fn () => $service->save($lea, $past, false, 60, [$integrales], null, null),
            'archived notion' => fn () => $service->save($lea, $past, false, 60, [$old], null, null),
            'odd duration' => fn () => $service->save($lea, $past, false, 50, [$pointeurs], null, null),
            'too long' => fn () => $service->save($lea, $past, false, 300, [$pointeurs], null, null),
        ];
        foreach ($cases as $name => $case) {
            try {
                $case();
                self::fail("accepted: $name");
            } catch (ReportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnAbsenceCountsNoTime(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $session = $this->session($this->slot('2026-11-23 17:00'), $c, $this->user('tom.bernard'), $lea);

        $report = $this->service(ReportService::class)->save($lea, $session, true, 60, [$this->notion($c, 'Pointeurs')], 'Pas prévenu', 'ignoré');

        self::assertTrue($report->isTuteeAbsent());
        self::assertSame(0, $report->getCountedMinutes());
        self::assertCount(0, $report->getNotions());
        self::assertNull($report->getAfter());
    }

    public function testSavingAgainUpdatesTheSameReport(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $pointeurs = $this->notion($c, 'Pointeurs');
        $fichiers = $this->notion($c, 'Fichiers');
        $session = $this->session($this->slot('2026-11-23 17:00'), $c, $this->user('tom.bernard'), $lea);
        $service = $this->service(ReportService::class);
        $first = $service->save($lea, $session, false, 60, [$pointeurs], null, null);
        $pointeurs->setArchived(true);
        $this->em->flush();

        $second = $service->save($lea, $session, false, 45, [$pointeurs, $fichiers], null, 'Mieux');

        self::assertSame($first->getId(), $second->getId());
        self::assertNotNull($second->getUpdatedAt());
        self::assertCount(2, $second->getNotions(), 'an archived notion can stay on a report that had it');
    }

    public function testRemindersAreGroupedPerTutorAndLimitedToTwo(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $quiet = $this->user('yanis.morel', teaches: [$c])->setNotifyReports(false);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $yesterday = $this->slot('2026-11-23 17:00');
        $this->session($yesterday, $c, $tom, $lea);
        $this->session($yesterday, $c, $ines, $lea);
        $this->session($this->slot('2026-11-23 15:00'), $c, $tom, $quiet);
        $this->session($this->slot('2026-11-02 17:00'), $c, $ines, $lea); // over 14 days ago: never reminded
        $this->session($this->slot('2026-11-24 17:00'), $c, $ines, $lea); // not over yet
        $service = $this->service(ReportService::class);

        self::assertSame(1, $service->remindMissing(), 'one email for Léa, none for Yanis who turned them off');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', 'lea.martin@isen-ouest.yncrea.fr');
        self::assertEmailSubjectContains($email, '2 fiches de séance à remplir');

        self::assertSame(0, $service->remindMissing(), 'nothing new right after');
        self::mockTime('2026-11-27 12:00:00 UTC');
        self::assertSame(1, $service->remindMissing(), 'second reminder 3 days later');
        self::assertEmailSubjectContains(self::getMailerMessage(1), '3 fiches de séance à remplir', 'the session of 24/11 is over by now');
        self::mockTime('2026-11-30 12:00:00 UTC');
        self::assertSame(1, $service->remindMissing(), 'second reminder for the session of 24/11 only');
        self::assertEmailSubjectContains(self::getMailerMessage(2), 'Fiche de séance à remplir : Langage C avec Ines');
        self::mockTime('2026-12-10 12:00:00 UTC');
        self::assertSame(0, $service->remindMissing(), 'never more than two');
    }
}
