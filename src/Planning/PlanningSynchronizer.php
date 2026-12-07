<?php

namespace App\Planning;

use App\Entity\CalendarEvent;
use App\Entity\SchoolClass;
use App\Entity\TutoringSlot;
use App\Mail\AppMailer;
use App\Repository\CalendarEventRepository;
use App\Repository\SchoolClassRepository;
use App\Repository\TutoringSlotRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Replaces the imported timetable of a class with the content of its feed,
 * then flags the class's tutoring slots that now overlap a course. It never
 * creates, moves or deletes a tutoring slot: only admins do that.
 */
final class PlanningSynchronizer
{
    /** Admins are warned once, after this many failures in a row. */
    public const ALERT_AFTER_FAILURES = 3;

    public function __construct(
        private readonly IcsFetcher $fetcher,
        private readonly IcsParser $parser,
        private readonly EntityManagerInterface $em,
        private readonly CalendarEventRepository $events,
        private readonly TutoringSlotRepository $slots,
        private readonly SchoolClassRepository $classes,
        private readonly AppMailer $mailer,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array<string, SyncResult> class label => result, for every active class with a feed */
    public function syncAll(): array
    {
        $results = [];
        foreach ($this->classes->findWithFeed() as $schoolClass) {
            $results[$schoolClass->getLabel()] = $this->sync($schoolClass);
        }

        return $results;
    }

    public function sync(SchoolClass $schoolClass): SyncResult
    {
        $now = $this->clock->now();
        $status = $schoolClass->getSync();
        $url = $schoolClass->getPlanningIcsUrl();

        try {
            $parsed = $this->parser->parse($this->fetcher->fetch($url));
            if ([] === $parsed) {
                // An empty feed is far more likely a broken export than a free month: keep the data.
                throw new \RuntimeException('Le flux ne contient aucun événement.');
            }
        } catch (\Throwable $e) {
            // The feed address is a secret: it must not appear in pages or emails.
            $error = $this->fetcher->redact($e->getMessage(), $url);
            $status->recordFailure($now, $error);
            $this->em->flush();
            $this->logger->warning('Timetable sync failed for {class}: {error}', ['class' => $schoolClass->getLabel(), 'error' => $error]);
            if (self::ALERT_AFTER_FAILURES === $status->getFailedAttempts()) {
                $this->mailer->syncFailing($schoolClass);
            }

            return new SyncResult(false, error: $error);
        }

        /** @var list<array{slot: TutoringSlot, event: CalendarEvent}> $newConflicts */
        $newConflicts = $this->em->wrapInTransaction(function () use ($parsed, $status, $now, $schoolClass): array {
            $this->events->deleteForClass($schoolClass);
            $imported = [];
            foreach ($parsed as $p) {
                $event = (new CalendarEvent($schoolClass, $p->startAt, $p->endAt))->fill($p->kind, $p->subject, $p->detail, $p->room, $p->teachers);
                $this->em->persist($event);
                $imported[] = $event;
            }
            $status->recordSuccess($now, count($imported));
            $conflicts = $this->detectConflicts($schoolClass, $imported, $now);
            $this->em->flush();

            return $conflicts;
        });

        foreach ($newConflicts as $conflict) {
            $this->mailer->slotConflict($conflict['slot'], $conflict['event']);
        }

        return new SyncResult(true, $status->getEventCount(), count($newConflicts));
    }

    /**
     * An event conflicts with a slot when it overlaps it without having exactly
     * the same times (the event the slot was created from is not a conflict).
     *
     * @param list<CalendarEvent> $events
     *
     * @return list<array{slot: TutoringSlot, event: CalendarEvent}> conflicts that are new
     */
    private function detectConflicts(SchoolClass $schoolClass, array $events, \DateTimeImmutable $now): array
    {
        $new = [];
        foreach ($this->slots->findUpcoming($schoolClass, $now, 500) as $slot) {
            $clash = null;
            foreach ($events as $event) {
                $overlaps = $event->getStartAt() < $slot->getEndAt() && $event->getEndAt() > $slot->getStartAt();
                // The event the slot was created from (same times) is not a conflict.
                $isOrigin = $slot->isFromEvent() && $event->sameTimesAs($slot->getStartAt(), $slot->getEndAt());
                if ($overlaps && !$isOrigin) {
                    $clash = $event;
                    break;
                }
            }

            if (null === $clash) {
                $slot->clearConflict();
                continue;
            }

            $paris = new \DateTimeZone('Europe/Paris');
            $note = sprintf(
                '%s, %s – %s',
                $clash->getLabel(),
                $clash->getStartAt()->setTimezone($paris)->format('H\hi'),
                $clash->getEndAt()->setTimezone($paris)->format('H\hi'),
            );
            if ($slot->markConflict($note, $now)) {
                $new[] = ['slot' => $slot, 'event' => $clash];
            }
        }

        return $new;
    }
}
