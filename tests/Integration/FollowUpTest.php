<?php

namespace App\Tests\Integration;

use App\Entity\TutoringRequest;
use App\Report\FollowUp;
use App\Report\ReportService;
use App\Stats\Filter;
use App\Stats\Period;

final class FollowUpTest extends ReportTestCase
{
    public function testHoursPerTutorAndPerTutee(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', seats: 3, teaches: [$c]);
        $nina = $this->user('nina.prigent', teaches: [$maths]);
        $this->user('hugo.idle', teaches: [$maths]); // tutor without any session
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $pointeurs = $this->notion($c, 'Pointeurs');
        $fichiers = $this->notion($c, 'Fichiers');
        $integrales = $this->notion($maths, 'Intégrales');
        $reports = $this->service(ReportService::class);

        // Monday: Léa helps Tom and Inès together (60 and 45 min) -> 1 h for Léa.
        $monday = $this->slot('2026-11-23 12:30');
        $reports->save($lea, $this->session($monday, $c, $tom, $lea), false, 60, [$pointeurs, $fichiers], null, null);
        $reports->save($lea, $this->session($monday, $c, $ines, $lea), false, 45, [$pointeurs], null, null);
        // Last week: Tom did not come to Nina's session, and Nina helped Inès (no report yet: slot length).
        $reports->save($nina, $this->session($this->slot('2026-11-17 17:00'), $maths, $tom, $nina), true, 0, [], null, null);
        $this->session($this->slot('2026-11-18 17:00', 90), $maths, $ines, $nina);
        // Next week: not counted yet.
        $this->session($this->slot('2026-11-30 17:00'), $c, $tom, $lea);

        $followUp = $this->service(FollowUp::class);
        $rows = $followUp->sessions();
        self::assertCount(4, $rows);

        $summary = $followUp->summary($rows);
        self::assertSame(60 + 0 + 90, $summary['tutorMinutes']);
        self::assertSame(60 + 45 + 0 + 90, $summary['tuteeMinutes']);
        self::assertSame(['filled' => 2, 'absent' => 1, 'missing' => 1], array_intersect_key($summary, ['filled' => 0, 'absent' => 0, 'missing' => 0]));
        self::assertSame(75, $summary['fillRate']);

        $tutors = array_column(array_map(static fn (array $t): array => ['name' => $t['user']->getFirstName(), 'line' => $t], $followUp->byTutor($rows)), 'line', 'name');
        self::assertSame(90, $tutors['Nina']['minutes']);
        self::assertSame(1, $tutors['Nina']['missing']);
        self::assertSame(1, $tutors['Nina']['absent']);
        self::assertSame(60, $tutors['Lea']['minutes']);
        self::assertSame(2, $tutors['Lea']['tutees']);
        self::assertSame(0, $tutors['Hugo']['sessions'], 'every tutor is listed');
        self::assertSame('Nina', $followUp->byTutor($rows)[0]['user']->getFirstName(), 'most hours first');

        $tutees = array_column(array_map(static fn (array $t): array => ['name' => $t['user']->getFirstName(), 'line' => $t], $followUp->byTutee($rows)), 'line', 'name');
        self::assertSame(['Mathématiques' => 90, 'Langage C' => 45], $tutees['Ines']['subjects']);
        self::assertSame(60, $tutees['Tom']['minutes'], 'the absence counts 0');
        self::assertSame(1, $tutees['Tom']['absent']);

        $notions = FollowUp::notions($rows);
        self::assertSame('Langage C', $notions[0]['subject']);
        self::assertSame(['name' => 'Pointeurs', 'count' => 2, 'asked' => 0, 'tutees' => 2], $notions[0]['notions'][0]);
        self::assertCount(1, $notions, 'absences and missing reports bring no notion');

        self::assertCount(2, $followUp->sessions(tutor: $lea));
        self::assertCount(2, $followUp->sessions(tutee: $tom));
        self::assertCount(2, $followUp->sessions(from: $this->paris('2026-11-20 00:00')), 'period filter');
        self::assertSame(['Langage C' => 60], FollowUp::minutesBySubject($followUp->sessions(tutor: $lea), true), 'a shared slot counts once for the tutor');
    }

    public function testAlertsWeeksFiltersAndAskedNotions(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', seats: 3, teaches: [$c]);
        $nina = $this->user('nina.prigent', teaches: [$maths]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $pointers = $this->notion($c, 'Pointeurs');
        $reports = $this->service(ReportService::class);

        // 8 days ago, Tom had asked for "Pointeurs": still no report, reminders are over -> late.
        $asked = new TutoringRequest($this->slot('2026-11-16 12:30'), $c, $tom, $lea, '', [$pointers]);
        $asked->accept(new \DateTimeImmutable(), null);
        $this->em->persist($asked);
        $this->em->flush();
        // Yesterday: missing too, but the tutor still has time.
        $this->session($this->slot('2026-11-23 12:30'), $c, $ines, $lea);
        // Tom missed two of Nina's sessions.
        $reports->save($nina, $this->session($this->slot('2026-11-10 17:00'), $maths, $tom, $nina), true, 0, [], null, null);
        $reports->save($nina, $this->session($this->slot('2026-11-17 17:00'), $maths, $tom, $nina), true, 0, [], null, null);

        $followUp = $this->service(FollowUp::class);
        $rows = $followUp->sessions();
        $alerts = $followUp->alerts($rows);
        self::assertCount(1, $alerts['lateReports']);
        self::assertSame($lea, $alerts['lateReports'][0]['user']);
        self::assertSame(1, $alerts['lateReports'][0]['count']);
        self::assertCount(1, $alerts['absences']);
        self::assertSame([$tom, 2], [$alerts['absences'][0]['user'], $alerts['absences'][0]['count']]);

        $now = new \DateTimeImmutable(self::NOW);
        self::assertCount(2, $followUp->forFilter(new Filter(Period::resolve('all', null, null, $now, 'Europe/Paris'), $c)), 'subject filter');
        $custom = new Filter(Period::resolve('custom', '2026-11-20', '2026-11-23', $now, 'Europe/Paris'));
        self::assertCount(1, $followUp->forFilter($custom), 'last day included, earlier days left out');

        $weeks = [];
        foreach ($followUp->weekly($rows, true, new Filter(Period::resolve('30d', null, null, $now, 'Europe/Paris'))) as $w) {
            $weeks[$w['week']->format('Y-m-d')] = $w['minutes'];
        }
        self::assertSame(['2026-11-09' => 0, '2026-11-16' => 60, '2026-11-23' => 60], array_slice($weeks, -3, 3, true), 'absences count 0, missing reports the slot length');
        self::assertArrayNotHasKey('2026-11-30', $weeks, 'the chart stops at the current week');

        $notions = FollowUp::notions($rows);
        self::assertSame(['name' => 'Pointeurs', 'count' => 0, 'asked' => 1, 'tutees' => 1], $notions[0]['notions'][0], 'asked, not seen yet');
    }
}
