<?php

namespace App\Command;

use App\Entity\Subject;
use App\Repository\SubjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Adds the subjects found in the FISA3C timetable (safe to run twice). */
#[AsCommand(name: 'app:subjects:seed', description: 'Creates the default subjects of the class')]
final class SeedSubjectsCommand
{
    public const DEFAULT_SUBJECTS = ['Anglais', 'FHS', 'Langage C', 'Mathématiques', 'Physique', 'Probabilités'];

    public function __construct(private readonly SubjectRepository $subjects, private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $added = 0;
        foreach (self::DEFAULT_SUBJECTS as $name) {
            if (null === $this->subjects->findOneBy(['name' => $name])) {
                $this->em->persist(new Subject($name));
                ++$added;
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d subject(s) added.', $added));

        return Command::SUCCESS;
    }
}
