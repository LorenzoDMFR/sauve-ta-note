<?php

namespace App\Planning;

use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as IcsDateTime;
use Sabre\VObject\Reader;

/**
 * Reads an ICS document and returns its timed events in UTC.
 * All-day events are skipped (they are not courses).
 */
final class IcsParser
{
    public function __construct(
        private readonly SummarySplitter $splitter,
        private readonly string $appTimezone,
    ) {
    }

    /** @return list<ParsedEvent> */
    public function parse(string $ics): array
    {
        $calendar = Reader::read($ics, Reader::OPTION_FORGIVING);
        if (null === $calendar) {
            throw new \RuntimeException('Le flux ICS est vide.');
        }

        // Floating times (no timezone) are read as local school time.
        $local = new \DateTimeZone($this->appTimezone);
        $utc = new \DateTimeZone('UTC');
        $events = [];

        foreach ($calendar->select('VEVENT') as $vevent) {
            if (!$vevent instanceof VEvent || !$vevent->DTSTART instanceof IcsDateTime || !$vevent->DTSTART->hasTime()) {
                continue;
            }
            $start = $vevent->DTSTART->getDateTime($local);
            if (null === $start) {
                continue;
            }
            $end = $this->endOf($vevent, $start, $local);
            if ($end <= $start) {
                continue;
            }

            $summary = (string) ($vevent->SUMMARY ?? '');
            $parts = $this->splitter->split($summary);
            $location = trim((string) ($vevent->LOCATION ?? ''));

            $events[] = new ParsedEvent(
                $start->setTimezone($utc),
                $end->setTimezone($utc),
                $parts['kind'],
                $parts['subject'],
                $parts['detail'],
                '' !== $location ? $location : $parts['room'],
                $parts['teachers'],
            );
        }

        usort($events, static fn (ParsedEvent $a, ParsedEvent $b): int => $a->startAt <=> $b->startAt);

        return $events;
    }

    private function endOf(VEvent $vevent, \DateTimeImmutable $start, \DateTimeZone $local): \DateTimeImmutable
    {
        if ($vevent->DTEND instanceof IcsDateTime) {
            $end = $vevent->DTEND->getDateTime($local);
            if (null !== $end) {
                return $end;
            }
        }
        if (isset($vevent->DURATION)) {
            return $start->add($vevent->DURATION->getDateInterval());
        }

        return $start->modify('+1 hour');
    }
}
