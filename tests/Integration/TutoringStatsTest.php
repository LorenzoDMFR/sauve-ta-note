<?php

namespace App\Tests\Integration;

use App\Entity\Notion;
use App\Entity\SessionReport;
use App\Entity\TutoringRequest;
use App\Stats\ColumnChart;
use App\Stats\Filter;
use App\Stats\Period;
use App\Stats\TutoringStats;

final class TutoringStatsTest extends IntegrationTestCase
{
    public function testCountsPerSubjectTutorAndWeek(): void
    {
        $c = $this->subject('Langage C');
        $en = $this->subject('Anglais');
        $this->subject('FHS'); // no tutor, no request
        $lea = $this->user('lea.martin', seats: 3, teaches: [$c]);
        $paul = $this->user('paul.guerin', teaches: [$en]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');

        $tue = $this->slot('2026-11-24 16:30');  // week of 23/11
        $wed = $this->slot('2026-11-25 17:00');  // week of 23/11
        $next = $this->slot('2026-12-02 16:45'); // week of 30/11

        $this->request($tue, $c, $tom, $lea, 'done');
        $this->request($tue, $c, $ines, $lea, 'done');     // same slot: 1 hour for Léa, 2 sessions
        $this->request($wed, $c, $tom, $lea, 'accepted');  // Tom again in C: still 1 student
        $this->request($next, $en, $ines, $paul, 'accepted');
        $this->request($next, $c, $tom, $lea, 'declined');
        $this->request($wed, $en, $ines, $paul, 'expired');

        $stats = $this->service(TutoringStats::class);
        $summary = $stats->summary(null);
        self::assertSame(4, $summary['sessions']);
        self::assertSame(2, $summary['tutees'], 'Tom and Inès');
        self::assertSame(2, $summary['tutors']);
        self::assertSame(3.0, $summary['hours'], 'Léa 2 slots + Paul 1 slot');
        self::assertSame(2, $summary['unmet']);
        self::assertSame(67, $summary['acceptanceRate'], '4 accepted out of 6 answered');

        $bySubject = array_column($stats->bySubject(null), null, 'subject');
        $langC = $bySubject['Langage C'];
        unset($langC['id']);
        self::assertSame(['subject' => 'Langage C', 'tutees' => 2, 'sessions' => 3, 'requests' => 4, 'pending' => 0, 'unmet' => 1, 'tutors' => 1], $langC);
        self::assertSame(1, $bySubject['Anglais']['tutees']);
        self::assertSame(0, $bySubject['FHS']['requests'], 'active subjects without requests are listed with zeros');
        self::assertSame('Langage C', $stats->bySubject(null)[0]['subject'], 'most helped first');

        $tutors = $stats->topTutors(null);
        self::assertSame('Lea Martin', $tutors[0]['name']);
        self::assertSame(2, $tutors[0]['slots']);
        self::assertSame(3, $tutors[0]['sessions']);
        self::assertSame(2.0, $tutors[0]['hours']);

        self::assertSame(['FHS'], $stats->subjectsWithoutTutor());

        $weeks = $stats->weekly(null);
        $byMonday = [];
        foreach ($weeks as $w) {
            $byMonday[$w['week']->format('Y-m-d')] = $w['sessions'];
        }
        self::assertSame(3, $byMonday['2026-11-23']);
        self::assertSame(1, $byMonday['2026-11-30']);
    }

    public function testFilterAndRequestedNotions(): void
    {
        $c = $this->subject('Langage C');
        $en = $this->subject('Anglais');
        $lea = $this->user('lea.martin', seats: 3, teaches: [$c]);
        $paul = $this->user('paul.guerin', teaches: [$en]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $this->em->persist($pointers = new Notion($c, 'Pointeurs'));
        $this->em->persist($lists = new Notion($c, 'Listes chaînées'));
        $this->em->persist($oral = new Notion($en, 'Oral'));

        $monday = $this->slot('2026-11-23 12:30');
        $tomAsk = new TutoringRequest($monday, $c, $tom, $lea, '', [$pointers, $lists]);
        $tomAsk->accept(new \DateTimeImmutable(), null);
        $inesAsk = new TutoringRequest($monday, $c, $ines, $lea, '', [$pointers]);
        $inesAsk->accept(new \DateTimeImmutable(), null);
        $this->em->persist($tomAsk);
        $this->em->persist($inesAsk);
        $this->em->persist(new TutoringRequest($this->slot('2026-11-02 12:30'), $en, $ines, $paul, '', [$oral]));
        // Tom's report covers "Pointeurs" only.
        $report = new SessionReport($tomAsk, new \DateTimeImmutable());
        $report->fill(false, 60, [$pointers], null, null);
        $this->em->persist($report);
        $this->em->flush();

        $stats = $this->service(TutoringStats::class);
        $now = new \DateTimeImmutable(self::NOW);
        $all = new Filter(Period::resolve('all', null, null, $now, 'Europe/Paris'), [$this->defaultClass()]);

        $notions = $stats->requestedNotions($all);
        self::assertSame('Langage C', $notions[0]['subject'], 'most asked subject first');
        self::assertSame(2, $notions[0]['requests']);
        self::assertSame([
            ['name' => 'Pointeurs', 'asked' => 2, 'seen' => 1],
            ['name' => 'Listes chaînées', 'asked' => 1, 'seen' => 0],
        ], $notions[0]['notions']);

        $onlyC = new Filter($all->period, [$this->defaultClass()], null, $c);
        self::assertCount(1, $stats->requestedNotions($onlyC));
        self::assertSame(['Langage C'], array_column($stats->bySubject($onlyC), 'subject'));
        self::assertSame(2, $stats->summary($onlyC)['requests']);

        $november = new Filter(Period::resolve('custom', '2026-11-01', '2026-11-15', $now, 'Europe/Paris'), [$this->defaultClass()]);
        self::assertSame(1, $stats->summary($november)['requests'], 'only the English request on 2 November');
        self::assertCount(3, $stats->weekly($november), 'weeks of 26/10, 2/11 and 9/11');
    }

    public function testStatisticsStayInsideTheClassesShown(): void
    {
        $fisa3a = $this->schoolClass('FISA3A');
        $cInC = $this->subject('Langage C');
        $cInA = $this->subject('Langage C', $fisa3a);
        $this->subject('FHS', $fisa3a); // nobody teaches it in FISA3A
        $lea = $this->user('lea.martin', teaches: [$cInC]);
        $lucas = $this->user('lucas.henry', teaches: [$cInA], class: $fisa3a);
        $this->request($this->slot('2026-11-25 17:00'), $cInC, $this->user('tom.bernard'), $lea, 'accepted');
        $this->request($this->slot('2026-11-25 17:00', class: $fisa3a), $cInA, $this->user('emma.leroy', class: $fisa3a), $lucas, 'accepted');

        $stats = $this->service(TutoringStats::class);
        $period = Period::resolve('all', null, null, new \DateTimeImmutable(self::NOW), 'Europe/Paris');
        $both = new Filter($period, [$this->defaultClass(), $fisa3a]);
        $onlyA = new Filter($period, [$this->defaultClass(), $fisa3a], $fisa3a);

        self::assertSame(2, $stats->summary($both)['sessions']);
        self::assertSame(1, $stats->summary($onlyA)['sessions']);
        $names = array_column($stats->bySubject($both), 'subject');
        sort($names);
        self::assertSame(['FHS · FISA3A', 'Langage C · FISA3A', 'Langage C · FISA3C'], $names, 'same subject name in two classes: two lines');
        self::assertSame(['Langage C'], array_column(array_filter($stats->bySubject($onlyA), static fn ($r) => $r['requests'] > 0), 'subject'));
        self::assertSame(['FHS'], $stats->subjectsWithoutTutor($onlyA));
        self::assertSame([], $stats->subjectsWithoutTutor(new Filter($period, [$this->defaultClass()])));
    }

    public function testColumnChartGeometry(): void
    {
        $chart = ColumnChart::build([
            ['label' => 'a', 'value' => 0, 'title' => ''],
            ['label' => 'b', 'value' => 6, 'title' => ''],
            ['label' => 'c', 'value' => 3, 'title' => ''],
        ]);
        self::assertSame(8, ColumnChart::niceMax(6));
        self::assertLessThanOrEqual(24, $chart['columns'][1]['width']);
        self::assertTrue($chart['columns'][1]['showValue'], 'only the highest column is labelled');
        self::assertFalse($chart['columns'][2]['showValue']);
        self::assertSame(0.0, (float) $chart['columns'][0]['height']);
        self::assertSame(0, $chart['ticks'][0]['value']);
    }

    private function request($slot, $subject, $tutee, $tutor, string $status): void
    {
        $r = new TutoringRequest($slot, $subject, $tutee, $tutor, 'Aide');
        match ($status) {
            'accepted' => $r->accept(new \DateTimeImmutable(), null),
            'done' => (function () use ($r) { $r->accept(new \DateTimeImmutable(), null); $r->complete(); })(),
            'declined' => $r->decline(new \DateTimeImmutable(), null),
            'expired' => $r->expire(),
            default => null,
        };
        $this->em->persist($r);
        $this->em->flush();
    }
}
