<?php

namespace App\Report;

use App\Entity\Notion;
use App\Entity\SessionReport;
use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Mail\AppMailer;
use App\Repository\SessionReportRepository;
use App\Repository\TutoringRequestRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Session reports: after each session, the tutor fills one report per tutee.
 * Every rule is checked here, whatever the page shows.
 */
final class ReportService
{
    /** Second email if the report is still missing this many days after the session. */
    public const REMINDER_AFTER_DAYS = 3;
    /** No email for sessions older than this (e.g. sessions before the reports existed). */
    public const REMIND_MAX_AGE_DAYS = 14;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SessionReportRepository $reports,
        private readonly TutoringRequestRepository $requests,
        private readonly AppMailer $mailer,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The tutor can fill (or correct) the report once the session is over. */
    public function canFill(User $user, TutoringRequest $request): bool
    {
        return $request->getTutor() === $user && $request->isPastSession($this->clock->now());
    }

    /** The report is visible to its tutor, its tutee and the admins of the class. */
    public function canView(User $user, TutoringRequest $request): bool
    {
        return $request->involves($user) || $user->isAdminOf($request->getSlot()->getSchoolClass());
    }

    /**
     * Creates or updates the report of a session.
     *
     * @param list<Notion> $notions
     */
    public function save(User $tutor, TutoringRequest $request, bool $absent, int $minutes, array $notions, ?string $before, ?string $after): SessionReport
    {
        if ($request->getTutor() !== $tutor) {
            throw new ReportException('Seul le tuteur de la séance remplit sa fiche.');
        }
        $now = $this->clock->now();
        if (!$request->isPastSession($now)) {
            throw new ReportException('La fiche se remplit une fois la séance terminée.');
        }

        $report = $this->reports->findOneByRequest($request);
        $subject = $request->getSubject();
        $unique = [];
        // Absent tutee: the notions sent by the (hidden) checkboxes are ignored.
        foreach ($absent ? [] : $notions as $notion) {
            if ($notion->getSubject() !== $subject) {
                throw new ReportException(sprintf('« %s » n’est pas une notion de %s.', $notion->getName(), $subject->getName()));
            }
            // An archived notion can stay on a report that already had it, not be added.
            if ($notion->isArchived() && !($report?->hasNotion($notion) ?? false)) {
                throw new ReportException(sprintf('« %s » n’est plus proposée.', $notion->getName()));
            }
            $unique[spl_object_id($notion)] = $notion;
        }
        if (!$absent) {
            if ([] === $unique) {
                throw new ReportException('Coche au moins une notion vue pendant la séance.');
            }
            if ($minutes < SessionReport::DURATION_STEP || $minutes > SessionReport::DURATION_MAX || 0 !== $minutes % SessionReport::DURATION_STEP) {
                throw new ReportException('Durée invalide.');
            }
        }
        foreach ([$before, $after] as $text) {
            if (mb_strlen(trim((string) $text)) > SessionReport::TEXT_MAX) {
                throw new ReportException(sprintf('Les commentaires font au plus %d caractères.', SessionReport::TEXT_MAX));
            }
        }

        if (null === $report) {
            $report = new SessionReport($request, $now);
            $this->em->persist($report);
        } else {
            $report->touch($now);
        }
        $report->fill($absent, $minutes, array_values($unique), $before, $after);
        // The session is over: no need to wait for the cron to mark it done.
        if ($request->isAccepted()) {
            $request->complete();
        }

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Double click on "Enregistrer": the first click already created the report.
            throw new ReportException('Cette fiche vient d’être enregistrée.', previous: $e);
        }

        return $report;
    }

    /**
     * Emails tutors about missing reports: once when the session is over,
     * once more REMINDER_AFTER_DAYS later. One email per tutor, listing every session.
     *
     * @return int emails sent
     */
    public function remindMissing(): int
    {
        $now = $this->clock->now();
        $byTutor = [];
        $missing = $this->requests->findMissingReports($now, $now->modify(sprintf('-%d days', self::REMIND_MAX_AGE_DAYS)), 2);
        foreach ($missing as $request) {
            $due = 0 === $request->getReportReminders()
                || $request->getReportRemindedAt() <= $now->modify(sprintf('-%d days', self::REMINDER_AFTER_DAYS));
            if ($due) {
                $byTutor[$request->getTutor()->getId()][] = $request;
            }
        }

        $sent = 0;
        foreach ($byTutor as $requests) {
            foreach ($requests as $request) {
                $request->markReportReminded($now);
            }
            $this->em->flush();
            $tutor = $requests[0]->getTutor();
            if ($tutor->wantsReportEmails() && $tutor->isActive()) {
                $this->mailer->reportsToFill($tutor, $requests);
                ++$sent;
            }
        }

        return $sent;
    }
}
