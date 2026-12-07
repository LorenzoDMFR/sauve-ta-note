<?php

namespace App\Planning;

use App\Entity\CalendarEvent;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\SchoolClass;
use App\Entity\User;
use App\Repository\CalendarEventRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\TutoringSlotRepository;
use App\Tutoring\TutorFinder;
use Psr\Clock\ClockInterface;

/**
 * Builds everything the week page needs: one column per weekday, each block
 * placed in pixels (1 hour = 48 px, from 8:00 to 19:00, school time).
 */
final class WeekGrid
{
    public const START_HOUR = 8;
    public const END_HOUR = 19;
    public const PX_PER_HOUR = 48;
    public const CELL_MINUTES = 30;

    private const DAY_NAMES = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.'];
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private readonly CalendarEventRepository $events,
        private readonly TutoringSlotRepository $slots,
        private readonly TutoringRequestRepository $requests,
        private readonly TutorFinder $finder,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /** Monday 00:00 (school time) of the week that contains $date, or of the current week. */
    public function mondayOf(?string $date): \DateTimeImmutable
    {
        $tz = new \DateTimeZone($this->appTimezone);
        $day = null;
        if (null !== $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz) ?: null;
        }
        $day ??= $this->clock->now()->setTimezone($tz)->setTime(0, 0);

        // On Saturday and Sunday, show the coming week.
        if ((int) $day->format('N') >= 6) {
            $day = $day->modify('next monday');
        }

        return $day->modify('monday this week')->setTime(0, 0);
    }

    public function build(User $user, SchoolClass $schoolClass, \DateTimeImmutable $monday, bool $adminMode): array
    {
        $tz = new \DateTimeZone($this->appTimezone);
        $from = $monday->setTimezone(new \DateTimeZone('UTC'));
        $to = $monday->modify('+5 days')->setTimezone(new \DateTimeZone('UTC'));
        $now = $this->clock->now();
        $today = $now->setTimezone($tz)->format('Y-m-d');

        $events = $this->events->findBetween($schoolClass, $from, $to);
        $slots = $this->slots->findActiveBetween($schoolClass, $from, $to);
        $mine = $this->indexMyRequests($user, $slots);

        $days = [];
        for ($i = 0; $i < 5; ++$i) {
            $date = $monday->modify(sprintf('+%d days', $i));
            $days[$date->format('Y-m-d')] = [
                'date' => $date,
                'name' => self::DAY_NAMES[$i],
                'num' => $date->format('j'),
                'isToday' => $date->format('Y-m-d') === $today,
                'blocks' => [],
                'cells' => $adminMode ? $this->cells($date) : [],
            ];
        }

        foreach ($events as $event) {
            $key = $event->getStartAt()->setTimezone($tz)->format('Y-m-d');
            if (isset($days[$key]) && null !== ($block = $this->courseBlock($event, $tz))) {
                $days[$key]['blocks'][] = $block;
            }
        }

        $slotList = [];
        foreach ($slots as $slot) {
            $info = $this->slotInfo($slot, $user, $mine[$slot->getId()] ?? [], $now);
            $slotList[] = $info;
            $key = $slot->getStartAt()->setTimezone($tz)->format('Y-m-d');
            if (isset($days[$key]) && null !== ($position = $this->position($slot->getStartAt(), $slot->getEndAt(), $tz))) {
                $days[$key]['blocks'][] = ['type' => 'slot'] + $position + $info;
            }
        }

        $lastDay = $monday->modify('+4 days');

        return [
            'monday' => $monday,
            'label' => $this->weekLabel($monday, $lastDay),
            'previous' => $monday->modify('-7 days')->format('Y-m-d'),
            'next' => $monday->modify('+7 days')->format('Y-m-d'),
            'isCurrentWeek' => $monday == $this->mondayOf(null),
            'days' => array_values($days),
            'hours' => range(self::START_HOUR, self::END_HOUR),
            'height' => (self::END_HOUR - self::START_HOUR) * self::PX_PER_HOUR,
            'slots' => $slotList,
        ];
    }

    /** @return array<int, list<TutoringRequest>> slot id => active requests of this user */
    private function indexMyRequests(User $user, array $slots): array
    {
        $index = [];
        foreach ($this->requests->findActiveForUserOnSlots($user, $slots) as $request) {
            $index[$request->getSlot()->getId()][] = $request;
        }

        return $index;
    }

    /** @param list<TutoringRequest> $myRequests */
    private function slotInfo(TutoringSlot $slot, User $user, array $myRequests, \DateTimeImmutable $now): array
    {
        $asTutee = null;
        $asTutor = [];
        foreach ($myRequests as $request) {
            if ($request->getTutee() === $user) {
                $asTutee = $request;
            } else {
                $asTutor[] = $request;
            }
        }

        $info = [
            'slot' => $slot,
            'id' => $slot->getId(),
            'isPast' => $slot->hasStarted($now),
            'hasConflict' => $slot->hasConflict(),
            'room' => $slot->getRoom(),
        ];

        if (null !== $asTutee) {
            return $info + [
                'state' => 'mine',
                'label' => $asTutee->isAccepted() ? 'Ta séance' : 'Demande envoyée',
                'sub' => $asTutee->getSubject()->getName(),
                'status' => ($asTutee->isAccepted() ? 'Séance acceptée' : 'Demande en attente').' : '.$asTutee->getSubject()->getName().' avec '.$asTutee->getTutor()->getFirstName(),
            ];
        }
        if ([] !== $asTutor) {
            $pending = count(array_filter($asTutor, static fn (TutoringRequest $r): bool => $r->isPending()));
            $accepted = count($asTutor) - $pending;

            return $info + [
                'state' => 'tutor',
                'label' => 'Tuteur',
                'sub' => $pending > 0 ? $pending.' dem.' : $accepted.' tutoré'.($accepted > 1 ? 's' : ''),
                'status' => sprintf('Tu es tuteur : %d acceptée(s), %d en attente', $accepted, $pending),
            ];
        }

        $count = $info['isPast'] ? 0 : $this->finder->countWithSeatsLeft($slot, $user);

        return $info + [
            'state' => 'open',
            'label' => 'Tutorat',
            'sub' => $info['isPast'] ? 'passé' : $count.' tuteur'.($count > 1 ? 's' : ''),
            'status' => $info['isPast'] ? 'Créneau passé' : sprintf('%d tuteur%s disponible%s', $count, $count > 1 ? 's' : '', $count > 1 ? 's' : ''),
        ];
    }

    private function courseBlock(CalendarEvent $event, \DateTimeZone $tz): ?array
    {
        $position = $this->position($event->getStartAt(), $event->getEndAt(), $tz);
        if (null === $position) {
            return null;
        }

        $label = $event->getLabel();

        return ['type' => 'course', 'label' => $label, 'short' => self::shortLabel($label), 'room' => $event->getRoom(), 'event' => $event] + $position + [
            'startLocal' => $event->getStartAt()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'endLocal' => $event->getEndAt()->setTimezone($tz)->format('Y-m-d\TH:i'),
        ];
    }

    /** @return array{top: int, height: int, timeLabel: string}|null null when outside the visible hours */
    private function position(\DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeZone $tz): ?array
    {
        $s = $start->setTimezone($tz);
        $e = $end->setTimezone($tz);
        $startMin = (int) $s->format('G') * 60 + (int) $s->format('i');
        $endMin = (int) $e->format('G') * 60 + (int) $e->format('i');
        if ($e->format('Y-m-d') !== $s->format('Y-m-d')) {
            $endMin = 24 * 60;
        }
        $gridStart = self::START_HOUR * 60;
        $gridEnd = self::END_HOUR * 60;
        $startMin = max($startMin, $gridStart);
        $endMin = min($endMin, $gridEnd);
        if ($endMin <= $startMin) {
            return null;
        }

        return [
            'top' => intdiv(($startMin - $gridStart) * self::PX_PER_HOUR, 60),
            'height' => max(18, intdiv(($endMin - $startMin) * self::PX_PER_HOUR, 60) - 2),
            'timeLabel' => $s->format('G\hi').' – '.$e->format('G\hi'),
        ];
    }

    /** Short form for the narrow columns of a phone ("Mathématiques" gives "Maths"). */
    public static function shortLabel(string $label): string
    {
        $short = strtr($label, [
            'Mathématiques' => 'Maths',
            'Probabilités' => 'Probas',
            'Probalilités' => 'Probas',
            'Informatique' => 'Info',
            'Physique' => 'Phys.',
            'Parcours entreprendre' => 'Entrepr.',
            'Entreprendre' => 'Entrepr.',
        ]);

        // Safety net: a word of 12+ letters would be cut in the middle in a phone column.
        return (string) preg_replace_callback('/\p{L}{12,}/u', static fn (array $m): string => mb_substr($m[0], 0, 8).'.', $short);
    }

    /** Admin mode: one invisible button per half hour, to start a new slot there. */
    private function cells(\DateTimeImmutable $date): array
    {
        $cells = [];
        $height = intdiv(self::CELL_MINUTES * self::PX_PER_HOUR, 60);
        for ($m = self::START_HOUR * 60; $m < self::END_HOUR * 60; $m += self::CELL_MINUTES) {
            $cells[] = [
                'top' => intdiv(($m - self::START_HOUR * 60) * self::PX_PER_HOUR, 60),
                'height' => $height,
                'start' => $date->setTime(intdiv($m, 60), $m % 60)->format('Y-m-d\TH:i'),
                'label' => sprintf('%dh%02d', intdiv($m, 60), $m % 60),
            ];
        }

        return $cells;
    }

    private function weekLabel(\DateTimeImmutable $monday, \DateTimeImmutable $friday): string
    {
        $m1 = self::MONTHS[(int) $monday->format('n') - 1];
        $m2 = self::MONTHS[(int) $friday->format('n') - 1];

        return $m1 === $m2
            ? sprintf('%s – %s %s', $monday->format('j'), $friday->format('j'), $m2)
            : sprintf('%s %s – %s %s', $monday->format('j'), $m1, $friday->format('j'), $m2);
    }
}
