<?php

namespace App\Stats;

/**
 * A period for the admin pages: a preset (30 days, school year, everything)
 * or dates chosen by hand. Bounds are in UTC: from is included, to is excluded
 * (null = no bound). The previous period of the same length is used for the trends.
 */
final class Period
{
    public const PRESETS = ['30d' => '30 jours', 's1' => 'Semestre 1', 's2' => 'Semestre 2', 'year' => 'Année scolaire', 'all' => 'Tout'];
    public const DEFAULT = 'year';

    private function __construct(
        public readonly string $key,
        public readonly ?\DateTimeImmutable $from,
        public readonly ?\DateTimeImmutable $to,
        public readonly string $label,
        /** Dates typed in the form (Y-m-d, school time), for the custom period. */
        public readonly ?string $fromDay = null,
        public readonly ?string $toDay = null,
        private readonly ?\DateTimeImmutable $previousFrom = null,
        private readonly ?\DateTimeImmutable $previousTo = null,
        public readonly ?string $previousLabel = null,
    ) {
    }

    /**
     * @param ?string $key  30d, year, all or custom (anything else: the school year)
     * @param ?string $from first day (Y-m-d) of a custom period
     * @param ?string $to   last day (Y-m-d, included) of a custom period
     */
    public static function resolve(?string $key, ?string $from, ?string $to, \DateTimeImmutable $now, string $timezone): self
    {
        $tz = new \DateTimeZone($timezone);
        $utc = new \DateTimeZone('UTC');
        $today = $now->setTimezone($tz)->setTime(0, 0);

        if ('custom' === $key) {
            $start = self::day($from, $tz);
            $end = self::day($to, $tz);
            if (null !== $start && null !== $end && $start <= $end) {
                $endExcluded = $end->modify('+1 day');
                $length = $start->diff($endExcluded)->days;

                return new self(
                    'custom',
                    $start->setTimezone($utc),
                    $endExcluded->setTimezone($utc),
                    sprintf('Du %s au %s', self::format($start), self::format($end)),
                    $start->format('Y-m-d'),
                    $end->format('Y-m-d'),
                    $start->modify(sprintf('-%d days', $length))->setTimezone($utc),
                    $start->setTimezone($utc),
                    sprintf('aux %d jours d’avant', $length),
                );
            }
        }

        return match ($key) {
            '30d' => new self(
                '30d',
                $today->modify('-30 days')->setTimezone($utc),
                null,
                '30 derniers jours',
                previousFrom: $today->modify('-60 days')->setTimezone($utc),
                previousTo: $today->modify('-30 days')->setTimezone($utc),
                previousLabel: 'aux 30 jours d’avant',
            ),
            'all' => new self('all', null, null, 'Depuis le début'),
            's1', 's2' => self::semester(self::schoolYearStart($today), 's1' === $key ? 1 : 2, $timezone),
            default => self::schoolYear($now, $today, $utc),
        };
    }

    public function isCustom(): bool
    {
        return 'custom' === $this->key;
    }

    /** The period just before, of the same length, or null for "everything". */
    public function previous(): ?self
    {
        if (null === $this->previousFrom) {
            return null;
        }

        return new self('previous', $this->previousFrom, $this->previousTo, (string) $this->previousLabel);
    }

    /** @return array<string, string> query parameters that give this period back */
    public function query(): array
    {
        return $this->isCustom()
            ? ['period' => 'custom', 'from' => (string) $this->fromDay, 'to' => (string) $this->toDay]
            : ['period' => $this->key];
    }

    /** Is this date (UTC) inside the period? */
    public function contains(\DateTimeImmutable $date): bool
    {
        return (null === $this->from || $date >= $this->from) && (null === $this->to || $date < $this->to);
    }

    /** First calendar year of the school year of a day: 2026 for "2026-2027". */
    public static function schoolYearStart(\DateTimeImmutable $day): int
    {
        return (int) $day->format('n') >= 9 ? (int) $day->format('Y') : (int) $day->format('Y') - 1;
    }

    /**
     * A semester of a school year: 1 = September to January, 2 = February to August.
     * Compared with the previous semester.
     */
    public static function semester(int $schoolYearStart, int $number, string $timezone): self
    {
        $tz = new \DateTimeZone($timezone);
        $utc = new \DateTimeZone('UTC');
        $bounds = static fn (int $year, int $n): array => 1 === $n
            ? [new \DateTimeImmutable(sprintf('%d-09-01', $year), $tz), new \DateTimeImmutable(sprintf('%d-02-01', $year + 1), $tz)]
            : [new \DateTimeImmutable(sprintf('%d-02-01', $year + 1), $tz), new \DateTimeImmutable(sprintf('%d-09-01', $year + 1), $tz)];
        [$start, $end] = $bounds($schoolYearStart, $number);
        [$prevStart, $prevEnd] = 1 === $number ? $bounds($schoolYearStart - 1, 2) : $bounds($schoolYearStart, 1);

        return new self(
            's'.$number,
            $start->setTimezone($utc),
            $end->setTimezone($utc),
            sprintf('Semestre %d · %d-%d', $number, $schoolYearStart, $schoolYearStart + 1),
            previousFrom: $prevStart->setTimezone($utc),
            previousTo: $prevEnd->setTimezone($utc),
            previousLabel: 'au semestre précédent',
        );
    }

    /** The school year starts on 1 September; it is compared with the previous one up to the same day. */
    private static function schoolYear(\DateTimeImmutable $now, \DateTimeImmutable $today, \DateTimeZone $utc): self
    {
        $year = (int) $today->format('n') >= 9 ? (int) $today->format('Y') : (int) $today->format('Y') - 1;
        $start = $today->setDate($year, 9, 1);

        return new self(
            'year',
            $start->setTimezone($utc),
            null,
            sprintf('Année scolaire %d-%d', $year, $year + 1),
            previousFrom: $start->modify('-1 year')->setTimezone($utc),
            previousTo: $now->modify('-1 year'),
            previousLabel: 'à l’an dernier, à la même date',
        );
    }

    private static function day(?string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (null === $value || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);

        return false === $day || $day->format('Y-m-d') !== $value ? null : $day;
    }

    private static function format(\DateTimeImmutable $day): string
    {
        static $months = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

        return sprintf('%d %s %s', (int) $day->format('j'), $months[(int) $day->format('n') - 1], $day->format('Y'));
    }
}
