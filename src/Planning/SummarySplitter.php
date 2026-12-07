<?php

namespace App\Planning;

/**
 * Splits a WebAurion title into its parts. Example:
 *   "13h30 à 15h00 - Moho 1.6 ISEN - COURS - FHS - FHS - Etude des controverses  - Enseignant C - FISA3C 2026-2027"
 *    time            room            kind    subject detail (may contain " - ")     teachers      group
 * The time part is ignored: DTSTART/DTEND are the reliable source.
 */
final class SummarySplitter
{
    /** @return array{kind: string, subject: string, detail: string, room: string, teachers: string} */
    public function split(string $summary): array
    {
        $parts = array_map('trim', explode(' - ', $summary));

        if (count($parts) < 7) {
            // Unknown format: keep the whole title as the subject.
            return ['kind' => '', 'subject' => trim($summary), 'detail' => '', 'room' => '', 'teachers' => ''];
        }

        $count = count($parts);

        return [
            'room' => $this->cleanRoom($parts[1]),
            'kind' => $parts[2],
            'subject' => $parts[3],
            'detail' => implode(' - ', array_slice($parts, 4, $count - 6)),
            'teachers' => $parts[$count - 2],
        ];
    }

    /** "Moho 1.6 ISEN" gives "Moho 1.6". */
    private function cleanRoom(string $room): string
    {
        return trim((string) preg_replace('/\s+ISEN$/u', '', $room));
    }
}
