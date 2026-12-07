<?php

namespace App\Tests\Unit;

use App\Entity\CalendarEvent;
use App\Entity\SchoolClass;
use PHPUnit\Framework\TestCase;

final class CalendarEventTest extends TestCase
{
    private function label(string $kind, string $subject, string $detail): string
    {
        $event = new CalendarEvent(new SchoolClass('FISA3C', '2026-2027'), new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'));

        return $event->fill($kind, $subject, $detail, '', '')->getLabel();
    }

    public function testShortLabels(): void
    {
        self::assertSame('Langage C', $this->label('COURS', 'Informatique', 'Algorithmique - Langage C'));
        self::assertSame('Mathématiques', $this->label('COURS', 'Mathématiques', 'Mathématiques'));
        self::assertSame('FHS', $this->label('COURS', 'FHS', 'FHS - Etude des controverses sociotechniques'));
        self::assertSame('TD Probalilités', $this->label('TD', 'Mathématiques', 'Probalilités'));
        self::assertSame('Réunion', $this->label('Réunion', 'Réunion', ''));
        self::assertSame('Cours', $this->label('', '', ''));
    }
}
