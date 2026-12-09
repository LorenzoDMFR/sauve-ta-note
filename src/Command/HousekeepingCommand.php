<?php

namespace App\Command;

use App\Report\ReportService;
use App\Repository\AdminLogRepository;
use App\Repository\LoginCodeRepository;
use App\Repository\TutoringRequestRepository;
use App\Tutoring\RequestService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Run by the host cron every 15 minutes: expirations, finished sessions, report reminders, purges. */
#[AsCommand(name: 'app:housekeeping', description: 'Expires unanswered requests, closes finished sessions, reminds missing reports, purges old data')]
final class HousekeepingCommand
{
    public function __construct(
        private readonly RequestService $requests,
        private readonly ReportService $reports,
        private readonly LoginCodeRepository $codes,
        private readonly TutoringRequestRepository $requestRepository,
        private readonly AdminLogRepository $history,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $now = $this->clock->now();
        $expired = $this->requests->expireOverdue();
        $done = $this->requests->completeEnded();
        $reminders = $this->reports->remindMissing();
        $codes = $this->codes->purgeCreatedBefore($now->modify('-1 day'));
        // Privacy: requests (and their reports) are kept one year after the session.
        $old = $this->requestRepository->purgeOlderThan($now->modify('-1 year'));
        $logs = $this->history->purgeOlderThan($now->modify('-1 year'));

        $io->writeln(sprintf('expired=%d done=%d report_reminders=%d purged_codes=%d purged_requests=%d purged_admin_logs=%d', $expired, $done, $reminders, $codes, $old, $logs));

        return Command::SUCCESS;
    }
}
