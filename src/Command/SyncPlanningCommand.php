<?php

namespace App\Command;

use App\Planning\PlanningSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Run by the host cron every hour: 0 6-22 * * * php bin/console app:planning:sync */
#[AsCommand(name: 'app:planning:sync', description: 'Reads the timetable feed of every class and flags slot conflicts')]
final class SyncPlanningCommand
{
    public function __construct(private readonly PlanningSynchronizer $synchronizer)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $results = $this->synchronizer->syncAll();
        if ([] === $results) {
            $io->warning('No class has a timetable feed.');

            return Command::SUCCESS;
        }

        $failed = 0;
        foreach ($results as $label => $result) {
            if ($result->success) {
                $io->writeln(sprintf('%s: %d events imported, %d new conflict(s).', $label, $result->eventCount, $result->newConflicts));
            } else {
                $io->writeln(sprintf('<error>%s: sync failed: %s</error>', $label, $result->error));
                ++$failed;
            }
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
