<?php

namespace App\Tutoring;

use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Mail\AppMailer;
use App\Repository\TutoringRequestRepository;
use App\Repository\TutoringSlotRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Admin operations on tutoring slots. */
final class SlotManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TutoringSlotRepository $slots,
        private readonly TutoringRequestRepository $requests,
        private readonly AppMailer $mailer,
        private readonly ClockInterface $clock,
    ) {
    }

    public function create(User $admin, \DateTimeImmutable $start, \DateTimeImmutable $end, ?string $room, bool $fromEvent = false): TutoringSlot
    {
        $this->assertAdmin($admin);
        $start = $start->setTimezone(new \DateTimeZone('UTC'));
        $end = $end->setTimezone(new \DateTimeZone('UTC'));

        if ($start <= $this->clock->now()) {
            throw new TutoringException('Un créneau doit commencer dans le futur.');
        }
        foreach ([$start, $end] as $moment) {
            if (0 !== (int) $moment->format('s') || 0 !== ((int) $moment->format('i')) % TutoringSlot::STEP_MINUTES) {
                throw new TutoringException('Les heures doivent tomber sur un quart d’heure (00, 15, 30 ou 45).');
            }
        }
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes < TutoringSlot::MIN_MINUTES || $minutes > TutoringSlot::MAX_MINUTES) {
            throw new TutoringException('Un créneau dure entre 30 minutes et 3 heures.');
        }
        if ($this->slots->existsOverlapping($start, $end)) {
            throw new TutoringException('Ce créneau chevauche un autre créneau de tutorat.');
        }

        $slot = (new TutoringSlot($start, $end, $room, $admin))->setFromEvent($fromEvent);
        $this->em->persist($slot);
        try {
            $this->em->flush();
        } catch (DriverException $e) {
            // 23P01 = exclusion_violation: another admin created an overlapping slot at the same moment.
            if ('23P01' === $e->getSQLState()) {
                throw new TutoringException('Ce créneau chevauche un autre créneau de tutorat.', previous: $e);
            }
            throw $e;
        }

        return $slot;
    }

    public function updateRoom(User $admin, TutoringSlot $slot, ?string $room): void
    {
        $this->assertAdmin($admin);
        $oldRoom = $slot->getRoom();
        $slot->setRoom($room);
        $this->em->flush();

        if ($oldRoom === $slot->getRoom() || $slot->isCancelled() || $slot->hasStarted($this->clock->now())) {
            return;
        }
        // Sessions without a place chosen by the tutor happen in the slot room: warn both people.
        foreach ($this->requests->findActiveBySlot($slot) as $request) {
            if ($request->isAccepted() && null === $request->getPlace()) {
                $this->mailer->slotRoomChanged($request, $oldRoom);
            }
        }
    }

    /** Deletes the slot (soft delete) and cancels its active requests, with an email to each person. */
    public function cancel(User $admin, TutoringSlot $slot): int
    {
        $this->assertAdmin($admin);
        if ($slot->isCancelled()) {
            return 0;
        }

        $cancelled = $this->em->wrapInTransaction(function () use ($slot): array {
            $slot->cancel($this->clock->now());
            $affected = $this->requests->findActiveBySlot($slot);
            foreach ($affected as $request) {
                $request->cancel('admin', 'Le créneau a été supprimé par un admin.');
            }
            $this->em->flush();

            return $affected;
        });

        foreach ($cancelled as $request) {
            $this->mailer->slotCancelled($request);
        }

        return count($cancelled);
    }

    public function acknowledgeConflict(User $admin, TutoringSlot $slot): void
    {
        $this->assertAdmin($admin);
        $slot->acknowledgeConflict();
        $this->em->flush();
    }

    private function assertAdmin(User $user): void
    {
        if (!$user->isAdmin() || !$user->isActive()) {
            throw new TutoringException('Seuls les admins peuvent gérer les créneaux.');
        }
    }
}
