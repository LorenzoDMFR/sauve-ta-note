<?php

namespace App\Command;

use App\Entity\Subject;
use App\Repository\SchoolClassRepository;
use App\Repository\SubjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Adds the subjects found in the FISA3C timetable to a class (safe to run twice). */
#[AsCommand(name: 'app:subjects:seed', description: 'Creates the default subjects of a class')]
final class SeedSubjectsCommand
{
    public const DEFAULT_SUBJECTS = ['Anglais', 'FHS', 'Langage C', 'Mathématiques', 'Physique', 'Probabilités'];

    public function __construct(
        private readonly SubjectRepository $subjects,
        private readonly SchoolClassRepository $classes,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Class, e.g. "FISA3C 2026-2027"')] string $class): int
    {
        $schoolClass = $this->classes->findOneByLabel($class);
        if (null === $schoolClass) {
            $io->error(sprintf('Unknown class "%s".', $class));

            return Command::INVALID;
        }

        $added = 0;
        foreach (self::DEFAULT_SUBJECTS as $name) {
            if (null === $this->subjects->findOneBy(['schoolClass' => $schoolClass, 'name' => $name])) {
                $this->em->persist(new Subject($name, $schoolClass));
                ++$added;
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d subject(s) added to %s.', $added, $schoolClass->getLabel()));

        return Command::SUCCESS;
    }
}
