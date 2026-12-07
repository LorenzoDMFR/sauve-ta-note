<?php

namespace App\Tests\Unit;

use App\Stats\Period;
use App\Stats\Trend;
use PHPUnit\Framework\TestCase;

final class PeriodTest extends TestCase
{
    private const TZ = 'Europe/Paris';

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-24 10:00:00 UTC');
    }

    public function testSchoolYearStartsOnFirstSeptemberAndComparesWithLastYear(): void
    {
        $year = Period::resolve(null, null, null, $this->now(), self::TZ);
        self::assertSame('year', $year->key, 'default period');
        self::assertSame('2026-08-31 22:00', $year->from->format('Y-m-d H:i'));
        self::assertNull($year->to);
        self::assertSame('Année scolaire 2026-2027', $year->label);
        self::assertSame('2025-08-31 22:00', $year->previous()->from->format('Y-m-d H:i'));
        self::assertSame('2025-11-24 10:00', $year->previous()->to->format('Y-m-d H:i'), 'last year up to the same day');
        self::assertSame(['period' => 'year'], $year->query());
        self::assertSame('year', Period::resolve('nimporte', null, null, $this->now(), self::TZ)->key);
    }

    public function testThirtyDaysAndEverything(): void
    {
        $month = Period::resolve('30d', null, null, $this->now(), self::TZ);
        self::assertSame('2026-10-24 22:00', $month->from->format('Y-m-d H:i'), '25 October, midnight in Paris (still summer time)');
        self::assertEquals($month->from, $month->previous()->to);

        $all = Period::resolve('all', null, null, $this->now(), self::TZ);
        self::assertNull($all->from);
        self::assertNull($all->previous(), 'nothing to compare with');
        self::assertTrue($all->contains(new \DateTimeImmutable('2001-01-01')));
    }

    public function testCustomDatesIncludeTheLastDay(): void
    {
        $custom = Period::resolve('custom', '2026-11-01', '2026-11-15', $this->now(), self::TZ);
        self::assertTrue($custom->isCustom());
        self::assertSame('2026-10-31 23:00', $custom->from->format('Y-m-d H:i'));
        self::assertSame('2026-11-15 23:00', $custom->to->format('Y-m-d H:i'), 'the 15th is included');
        self::assertSame('Du 1 nov. 2026 au 15 nov. 2026', $custom->label);
        self::assertSame(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-15'], $custom->query());
        self::assertSame('2026-10-17', $custom->previous()->from->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d'), '15 days before');
        self::assertTrue($custom->contains(new \DateTimeImmutable('2026-11-15 20:00 UTC')));
        self::assertFalse($custom->contains(new \DateTimeImmutable('2026-11-16 00:00 Europe/Paris')));

        foreach ([['2026-11-15', '2026-11-01'], ['2026-02-30', '2026-03-01'], ['hier', ''], [null, null]] as [$from, $to]) {
            self::assertSame('year', Period::resolve('custom', $from, $to, $this->now(), self::TZ)->key, "invalid dates fall back: $from → $to");
        }
    }

    public function testTrends(): void
    {
        self::assertSame(['label' => '+3', 'direction' => 'up', 'tone' => 'good'], Trend::compare(5, 2));
        self::assertSame(['label' => '−2', 'direction' => 'down', 'tone' => 'good'], Trend::compare(1, 3, higherIsBetter: false));
        self::assertSame('+1 h 30', Trend::compare(150, 60, 'minutes')['label']);
        self::assertSame('−12 pts', Trend::compare(80, 92, 'percent')['label']);
        self::assertSame('flat', Trend::compare(4, 4)['direction']);
        self::assertNull(Trend::compare(4, null));
    }
}
