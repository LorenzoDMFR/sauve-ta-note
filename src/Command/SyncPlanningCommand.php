<?php

namespace App\Command;

use App\Planning\PlanningSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Run by the host cron every hour: 0 6-22 * * * php bin/console app:planning:sync */
#[AsCommand(name: 'app:planning:sync', description: 'Reads the class timetable feed and flags slot conflicts')]
final class SyncPlanningCommand
{
    public function __construct(private readonly PlanningSynchronizer $synchronizer)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $result = $this->synchronizer->sync();
        if (!$result->success) {
            $io->error('Sync failed: '.$result->error);

            return Command::FAILURE;
        }

        $io->success(sprintf('%d events imported, %d new conflict(s).', $result->eventCount, $result->newConflicts));

        return Command::SUCCESS;
    }
}
