<?php

namespace App\Tests\Integration;

use App\Export\AttestationService;
use App\Report\ReportService;
use App\Stats\Period;

final class AttestationServiceTest extends ReportTestCase
{
    public function testOnlyFilledReportsCountAndASharedSlotCountsOnce(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', seats: 3, teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $pointers = $this->notion($c, 'Pointeurs');
        $reports = $this->service(ReportService::class);

        // Monday: Tom (60 min) and Inès (45 min) together -> 1 h for Léa, 2 sessions.
        $monday = $this->slot('2026-11-23 12:30');
        $reports->save($lea, $this->session($monday, $c, $tom, $lea), false, 60, [$pointers], null, null);
        $reports->save($lea, $this->session($monday, $c, $ines, $lea), false, 45, [$pointers], null, null);
        // An absence and a missing report prove nothing.
        $reports->save($lea, $this->session($this->slot('2026-11-17 12:30'), $c, $tom, $lea), true, 0, [], null, null);
        $this->session($this->slot('2026-11-18 12:30'), $c, $ines, $lea);

        $service = $this->service(AttestationService::class);
        $data = $service->build($lea, Period::resolve('year', null, null, new \DateTimeImmutable(self::NOW), 'Europe/Paris'));

        self::assertSame(60, $data['minutes']);
        self::assertSame(2, $data['sessions']);
        self::assertSame(2, $data['tutees']);
        self::assertSame(1, $data['slots']);
        self::assertSame([['name' => 'Langage C', 'sessions' => 2, 'minutes' => 60]], $data['subjects']);
        self::assertSame([['name' => 'Pointeurs', 'count' => 2]], $data['notions']);
        self::assertCount(1, $data['list']);
        self::assertSame(2, $data['list'][0]['tutees']);
        self::assertSame('2026-09-01', $data['from']->format('Y-m-d'));

        // The code proves the figures; changing one breaks it.
        $checked = $service->verify($data['code']);
        self::assertNotNull($checked);
        self::assertSame($lea, $checked['tutor']);
        self::assertSame(60, $checked['minutes']);
        $parts = explode('.', $data['code']);
        $parts[3] = '600';
        self::assertNull($service->verify(implode('.', $parts)), 'tampered hours');
        self::assertNull($service->verify('n.importe.quoi'));
    }
}
