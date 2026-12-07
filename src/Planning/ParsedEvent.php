<?php

namespace App\Planning;

/** One timetable event read from the ICS feed (times in UTC). */
final readonly class ParsedEvent
{
    public function __construct(
        public \DateTimeImmutable $startAt,
        public \DateTimeImmutable $endAt,
        public string $kind,
        public string $subject,
        public string $detail,
        public string $room,
        public string $teachers,
    ) {
    }
}
