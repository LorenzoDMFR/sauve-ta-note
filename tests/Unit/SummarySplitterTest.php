<?php

namespace App\Tests\Unit;

use App\Planning\SummarySplitter;
use PHPUnit\Framework\TestCase;

final class SummarySplitterTest extends TestCase
{
    public function testSplitsAClassicTitle(): void
    {
        $parts = (new SummarySplitter())->split('09h00 à 10h30 - Moho 1.6 ISEN - COURS - Mathématiques - Mathématiques  - Enseignant A - FISA3C 2026-2027');

        self::assertSame('Moho 1.6', $parts['room']);
        self::assertSame('COURS', $parts['kind']);
        self::assertSame('Mathématiques', $parts['subject']);
        self::assertSame('Mathématiques', $parts['detail']);
        self::assertSame('Enseignant A', $parts['teachers']);
    }

    public function testKeepsDashesInsideTheDetail(): void
    {
        $parts = (new SummarySplitter())->split('13h30 à 15h00 - Moho 1.6 ISEN - COURS - FHS - FHS - Etude des controverses sociotechniques  - Enseignant C - FISA3C 2026-2027');

        self::assertSame('FHS', $parts['subject']);
        self::assertSame('FHS - Etude des controverses sociotechniques', $parts['detail']);
        self::assertSame('Enseignant C', $parts['teachers']);
    }

    public function testEmptyDetailAndSeveralTeachers(): void
    {
        $parts = (new SummarySplitter())->split('16h45 à 17h45 - Moho 1.4 ISEN - Réunion - Réunion -  - Enseignant G / Enseignant H - FISA3C 2026-2027');

        self::assertSame('Réunion', $parts['kind']);
        self::assertSame('', $parts['detail']);
        self::assertSame('Enseignant G / Enseignant H', $parts['teachers']);
    }

    public function testUnknownFormatKeepsTheWholeTitle(): void
    {
        $parts = (new SummarySplitter())->split('Journée portes ouvertes');

        self::assertSame('Journée portes ouvertes', $parts['subject']);
        self::assertSame('', $parts['kind']);
    }
}
