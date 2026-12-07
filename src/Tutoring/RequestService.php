<?php

namespace App\Tutoring;

use App\Entity\Notion;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Enum\RequestStatus;
use App\Mail\AppMailer;
use App\Repository\TutoringRequestRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The life of a tutoring request:
 *   pending → accepted → done
 *          ↘ declined / cancelled / expired
 * Every rule is checked here, on the server, whatever the page shows.
 */
final class RequestService
{
    /** A slot can be requested until this many hours before it starts. */
    public const REQUEST_DEADLINE_HOURS = 2;
    /** Pending requests expire this many hours before the slot starts. */
    public const EXPIRY_HOURS = 1;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TutoringRequestRepository $requests,
        private readonly TutorFinder $finder,
        private readonly AppMailer $mailer,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<Notion> $notions what the tutee wants to work on (from the subject's list)
     */
    public function create(User $tutee, TutoringSlot $slot, Subject $subject, User $tutor, string $message, array $notions = []): TutoringRequest
    {
        $now = $this->clock->now();

        if (!$tutee->isActive() || !$tutor->isActive()) {
            throw new TutoringException('Ce compte est suspendu.');
        }
        if ($slot->isCancelled()) {
            throw new TutoringException('Ce créneau a été supprimé.');
        }
        // Tutoring stays inside a class: the slot, the subject and both people belong to the same one.
        $schoolClass = $slot->getSchoolClass();
        if ($tutee->getSchoolClass() !== $schoolClass || $subject->getSchoolClass() !== $schoolClass || $tutor->getSchoolClass() !== $schoolClass) {
            throw new TutoringException('Ce créneau n’est pas celui de ta classe.');
        }
        if ($schoolClass->isArchived()) {
            throw new TutoringException('Cette classe est archivée.');
        }
        if ($slot->getStartAt() <= $now->modify(sprintf('+%d hours', self::REQUEST_DEADLINE_HOURS))) {
            throw new TutoringException('Trop tard : on peut demander un créneau jusqu’à 2 h avant son début.');
        }
        if ($tutor === $tutee) {
            throw new TutoringException('Tu ne peux pas être ton propre tuteur.');
        }
        if (!$subject->isActive() || !$tutor->teaches($subject)) {
            throw new TutoringException('Cette personne n’est pas tutrice dans cette matière.');
        }
        $unique = [];
        foreach ($notions as $notion) {
            if ($notion->getSubject() !== $subject) {
                throw new TutoringException(sprintf('« %s » n’est pas une notion de %s.', $notion->getName(), $subject->getName()));
            }
            if ($notion->isArchived()) {
                throw new TutoringException(sprintf('« %s » n’est plus proposée.', $notion->getName()));
            }
            $unique[spl_object_id($notion)] = $notion;
        }
        if (count($unique) > TutoringRequest::NOTIONS_MAX) {
            throw new TutoringException(sprintf('Choisis au plus %d notions : le tuteur saura mieux sur quoi se préparer.', TutoringRequest::NOTIONS_MAX));
        }
        // The notions say what to work on; without any, the message has to.
        if ([] === $unique && '' === trim($message)) {
            throw new TutoringException('Coche au moins une notion, ou explique dans le message ce qui te bloque.');
        }
        if (null !== $this->requests->findActiveAsTutee($tutee, $slot)) {
            throw new TutoringException('Tu as déjà une demande en cours sur ce créneau.');
        }
        if ([] !== $this->requests->findActiveForTutorOnSlot($tutee, $slot)) {
            throw new TutoringException('Tu as des demandes en tant que tuteur sur ce créneau : on ne peut pas être tuteur et tutoré en même temps.');
        }

        $available = null;
        foreach ($this->finder->tutorsFor($slot, $subject, $tutee) as $row) {
            if ($row['tutor'] === $tutor) {
                $available = $row;
                break;
            }
        }
        if (null === $available) {
            throw new TutoringException('Ce tuteur n’est pas disponible sur ce créneau.');
        }
        if (0 === $available['seatsLeft']) {
            throw new TutoringException('Ce tuteur n’a plus de place sur ce créneau.');
        }

        $request = new TutoringRequest($slot, $subject, $tutee, $tutor, $message, array_values($unique));
        $this->em->persist($request);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Double click: the partial unique index refused a second active request.
            throw new TutoringException('Tu as déjà une demande en cours sur ce créneau.', previous: $e);
        }

        $this->mailer->newRequest($request);

        return $request;
    }

    public function accept(TutoringRequest $request, User $tutor, ?string $place = null): void
    {
        if ($request->getTutor() !== $tutor) {
            throw new TutoringException('Cette demande ne t’est pas adressée.');
        }

        $autoDeclined = $this->em->wrapInTransaction(function () use ($request, $tutor, $place): array {
            // Lock the tutor row: two clicks on "Accepter" at the same time are handled one after the other.
            $this->em->lock($tutor, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($tutor);
            $this->em->refresh($request, LockMode::PESSIMISTIC_WRITE);

            $now = $this->clock->now();
            $slot = $request->getSlot();
            if (!$request->isPending()) {
                throw new TutoringException('Cette demande a déjà reçu une réponse.');
            }
            if (!$tutor->isActive() || !$request->getTutee()->isActive()) {
                throw new TutoringException('Ce compte est suspendu.');
            }
            if ($slot->isCancelled() || $slot->hasStarted($now)) {
                throw new TutoringException('Ce créneau n’est plus disponible.');
            }
            if (null !== $this->requests->findActiveAsTutee($tutor, $slot)) {
                throw new TutoringException('Tu es tutoré sur ce créneau : tu ne peux pas y être tuteur.');
            }

            $taken = $this->requests->countAccepted($tutor, $slot);
            if ($taken >= $tutor->getSeatsPerSlot()) {
                throw new TutoringException('Tu n’as plus de place sur ce créneau.');
            }

            $request->accept($now, $place);
            $declined = [];
            if ($taken + 1 >= $tutor->getSeatsPerSlot()) {
                foreach ($this->requests->findPendingForTutorOnSlot($tutor, $slot) as $other) {
                    if ($other !== $request) {
                        $other->decline($now, 'Plus de place sur ce créneau.');
                        $declined[] = $other;
                    }
                }
            }
            $this->em->flush();

            return $declined;
        });

        // Emails are sent only once the transaction is committed.
        $this->mailer->requestAccepted($request);
        foreach ($autoDeclined as $other) {
            $this->mailer->requestDeclined($other);
        }
    }

    public function decline(TutoringRequest $request, User $tutor, ?string $reason = null): void
    {
        if ($request->getTutor() !== $tutor) {
            throw new TutoringException('Cette demande ne t’est pas adressée.');
        }
        if (!$request->isPending()) {
            throw new TutoringException('Cette demande a déjà reçu une réponse.');
        }
        $request->decline($this->clock->now(), $reason);
        $this->em->flush();
        $this->mailer->requestDeclined($request);
    }

    /** The tutee cancels a request or a session, or the tutor cancels an accepted session. */
    public function cancel(TutoringRequest $request, User $user, ?string $reason = null): void
    {
        $isTutee = $request->getTutee() === $user;
        $isTutor = $request->getTutor() === $user;
        if (!$isTutee && !$isTutor) {
            throw new TutoringException('Cette demande ne te concerne pas.');
        }
        if (!$request->isActive()) {
            throw new TutoringException('Cette demande n’est plus active.');
        }
        if ($isTutor && !$isTutee && $request->isPending()) {
            throw new TutoringException('Pour une demande en attente, utilise « Refuser ».');
        }
        if ($request->getSlot()->hasStarted($this->clock->now())) {
            throw new TutoringException('Le créneau a déjà commencé.');
        }

        $request->cancel($isTutee ? 'tutee' : 'tutor', $reason);
        $this->em->flush();
        $this->mailer->requestCancelled($request, $user);
    }

    /** Pending requests that nobody answered expire 1 h before the slot. */
    public function expireOverdue(): int
    {
        $limit = $this->clock->now()->modify(sprintf('+%d hours', self::EXPIRY_HOURS));
        $expired = $this->requests->findPendingStartingBefore($limit);
        foreach ($expired as $request) {
            $request->expire();
        }
        $this->em->flush();
        foreach ($expired as $request) {
            $this->mailer->requestExpired($request);
        }

        return count($expired);
    }

    public function completeEnded(): int
    {
        return $this->requests->completeEndedBefore($this->clock->now());
    }

    public function isActiveStatus(RequestStatus $status): bool
    {
        return $status->isActive();
    }
}
