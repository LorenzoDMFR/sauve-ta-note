<?php

namespace App\Mail;

use App\Entity\CalendarEvent;
use App\Entity\SchoolClass;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Every email of the app, one method per event.
 * Links in emails only open pages: no action is ever triggered by a click
 * (mail scanners such as Microsoft Safe Links open links on their own).
 */
final class AppMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UserRepository $users,
        private readonly TutoringRequestRepository $requests,
        private readonly LoggerInterface $logger,
        private readonly string $mailerFrom,
    ) {
    }

    /** The login code must arrive: errors are not swallowed here. */
    public function loginCode(string $email, string $code): void
    {
        $this->mailer->send($this->email($email, 'Ton code de connexion : '.$code, 'emails/login_code.html.twig', ['code' => $code]));
    }

    public function newRequest(TutoringRequest $request): void
    {
        if ($request->getTutor()->wantsNewRequestEmails()) {
            $this->send($request->getTutor(), 'Nouvelle demande de tutorat : '.$request->getSubject()->getName(), 'emails/request_new.html.twig', ['request' => $request]);
        }
    }

    public function requestAccepted(TutoringRequest $request): void
    {
        if ($request->getTutee()->wantsAnswerEmails()) {
            $this->send($request->getTutee(), 'Demande acceptée : '.$request->getSubject()->getName(), 'emails/request_accepted.html.twig', ['request' => $request]);
        }
    }

    public function requestDeclined(TutoringRequest $request): void
    {
        if ($request->getTutee()->wantsAnswerEmails()) {
            $this->send($request->getTutee(), 'Demande refusée : '.$request->getSubject()->getName(), 'emails/request_declined.html.twig', ['request' => $request]);
        }
    }

    public function requestExpired(TutoringRequest $request): void
    {
        if ($request->getTutee()->wantsAnswerEmails()) {
            $this->send($request->getTutee(), 'Demande expirée : '.$request->getSubject()->getName(), 'emails/request_expired.html.twig', ['request' => $request]);
        }
    }

    /** A cancellation is always sent to the other person. */
    public function requestCancelled(TutoringRequest $request, User $by): void
    {
        $other = $request->getTutee() === $by ? $request->getTutor() : $request->getTutee();
        $this->send($other, 'Séance annulée : '.$request->getSubject()->getName(), 'emails/request_cancelled.html.twig', ['request' => $request, 'by' => $by]);
    }

    /**
     * Sessions over whose report is missing (one email per tutor).
     *
     * @param list<TutoringRequest> $requests
     */
    public function reportsToFill(User $tutor, array $requests): void
    {
        $count = count($requests);
        $subject = 1 === $count
            ? 'Fiche de séance à remplir : '.$requests[0]->getSubject()->getName().' avec '.$requests[0]->getTutee()->getFirstName()
            : sprintf('%d fiches de séance à remplir', $count);
        $this->send($tutor, $subject, 'emails/reports_to_fill.html.twig', ['requests' => $requests]);
    }

    public function slotCancelled(TutoringRequest $request): void
    {
        foreach ([$request->getTutee(), $request->getTutor()] as $user) {
            $this->send($user, 'Créneau de tutorat supprimé', 'emails/slot_cancelled.html.twig', ['request' => $request, 'recipient' => $user]);
        }
    }

    public function slotRoomChanged(TutoringRequest $request, ?string $oldRoom): void
    {
        foreach ([$request->getTutee(), $request->getTutor()] as $user) {
            $this->send($user, 'Changement de salle pour ta séance de tutorat', 'emails/slot_room_changed.html.twig', ['request' => $request, 'oldRoom' => $oldRoom]);
        }
    }

    public function slotConflict(TutoringSlot $slot, CalendarEvent $event): void
    {
        $recipients = [];
        foreach ($this->users->findAdminsOf($slot->getSchoolClass()) as $admin) {
            $recipients[$admin->getId()] = $admin;
        }
        foreach ($this->requests->findActiveBySlot($slot) as $request) {
            $recipients[$request->getTutee()->getId()] = $request->getTutee();
            $recipients[$request->getTutor()->getId()] = $request->getTutor();
        }
        foreach ($recipients as $user) {
            $this->send($user, 'Un cours est apparu sur un créneau de tutorat', 'emails/slot_conflict.html.twig', ['slot' => $slot, 'event' => $event, 'recipient' => $user]);
        }
    }

    public function syncFailing(SchoolClass $schoolClass): void
    {
        foreach ($this->users->findAdminsOf($schoolClass) as $admin) {
            $this->send($admin, sprintf('Le planning de %s ne se met plus à jour', $schoolClass->getLabel()), 'emails/sync_failing.html.twig', ['schoolClass' => $schoolClass, 'status' => $schoolClass->getSync()]);
        }
    }

    private function send(User $to, string $subject, string $template, array $context): void
    {
        if (!$to->isActive()) {
            return;
        }
        try {
            $this->mailer->send($this->email($to->getEmail(), $subject, $template, $context + ['user' => $to]));
        } catch (TransportExceptionInterface $e) {
            // A notification that fails must not cancel what the user just did.
            $this->logger->error('Email "{subject}" to {to} failed: {error}', ['subject' => $subject, 'to' => $to->getEmail(), 'error' => $e->getMessage()]);
        }
    }

    private function email(string $to, string $subject, string $template, array $context): TemplatedEmail
    {
        return (new TemplatedEmail())
            ->from(Address::create($this->mailerFrom))
            ->to($to)
            ->subject($subject)
            ->htmlTemplate($template)
            ->context($context);
    }
}
