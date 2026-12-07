<?php

namespace App\Tests\Unit;

use App\Planning\IcsParser;
use App\Planning\SummarySplitter;
use PHPUnit\Framework\TestCase;

final class IcsParserTest extends TestCase
{
    private function parser(): IcsParser
    {
        return new IcsParser(new SummarySplitter(), 'Europe/Paris');
    }

    public function testParsesTheSampleFeed(): void
    {
        $events = $this->parser()->parse((string) file_get_contents(__DIR__.'/../Fixtures/planning_sample.ics'));

        self::assertCount(64, $events);
        $first = $events[0];
        // DTSTART:20261123T080000Z is 9:00 in Paris (winter time).
        self::assertSame('2026-11-23 08:00', $first->startAt->format('Y-m-d H:i'));
        self::assertSame('UTC', $first->startAt->getTimezone()->getName());
        self::assertSame('2026-11-23 09:00', $first->startAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));
        self::assertSame('Mathématiques', $first->subject);
        self::assertSame('Moho 1.6', $first->room);
    }

    public function testHandlesTimezonesFloatingTimesAndAllDayEvents(): void
    {
        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//test//FR',
            'BEGIN:VEVENT', 'UID:a', 'DTSTART;TZID=Europe/Paris:20260330T090000', 'DTEND;TZID=Europe/Paris:20260330T103000', 'SUMMARY:Summer time course', 'LOCATION:Salle 1', 'END:VEVENT',
            'BEGIN:VEVENT', 'UID:b', 'DTSTART:20261201T140000', 'DURATION:PT1H', 'SUMMARY:Floating', 'END:VEVENT',
            'BEGIN:VEVENT', 'UID:c', 'DTSTART;VALUE=DATE:20261202', 'SUMMARY:All day', 'END:VEVENT',
            'END:VCALENDAR', '',
        ]);

        $events = $this->parser()->parse($ics);

        self::assertCount(2, $events, 'the all-day event is skipped');
        // 30 March 2026 is summer time in Paris: 9:00 local = 7:00 UTC.
        self::assertSame('2026-03-30 07:00', $events[0]->startAt->format('Y-m-d H:i'));
        self::assertSame('Salle 1', $events[0]->room, 'LOCATION wins over the title');
        // Floating 14:00 is read as Paris time (winter: UTC+1), 1 hour long.
        self::assertSame('2026-12-01 13:00', $events[1]->startAt->format('Y-m-d H:i'));
        self::assertSame('2026-12-01 14:00', $events[1]->endAt->format('Y-m-d H:i'));
    }
}
