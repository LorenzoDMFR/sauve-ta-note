<?php

namespace App\Command;

use App\Audit\AdminLogger;
use App\Auth\EmailPolicy;
use App\Entity\User;
use App\Repository\SchoolClassRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Names an admin (and creates the account if needed):
 *   php bin/console app:admin:promote prenom.nom@isen-ouest.yncrea.fr                            school admin
 *   php bin/console app:admin:promote prenom.nom@isen-ouest.yncrea.fr --class="FISA3C 2026-2027" admin of one class
 */
#[AsCommand(name: 'app:admin:promote', description: 'Makes an address school admin, or admin of one class with --class')]
final class PromoteAdminCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SchoolClassRepository $classes,
        private readonly EmailPolicy $policy,
        private readonly EntityManagerInterface $em,
        private readonly AdminLogger $history,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('School email address')] string $email,
        #[Option('Class to administer, e.g. "FISA3C 2026-2027" (school admin when omitted)')] ?string $class = null,
    ): int {
        $email = EmailPolicy::normalize($email);
        if (!$this->policy->hasSchoolDomain($email)) {
            $io->error('The address must end with @'.$this->policy->getDomain());

            return Command::INVALID;
        }

        $schoolClass = null;
        if (null !== $class) {
            $schoolClass = $this->classes->findOneByLabel($class);
            if (null === $schoolClass) {
                $io->error(sprintf('Unknown class "%s" (expected a name and a year, e.g. "FISA3C 2026-2027").', $class));

                return Command::INVALID;
            }
        }

        $user = $this->users->findOneByEmail($email) ?? new User($email);
        $user->setIsActive(true);
        null === $schoolClass ? $user->setIsAdmin(true) : $user->addAdministeredClass($schoolClass);
        $this->em->persist($user);
        $this->history->record('admin.promoted', sprintf('%s nommé %s', $user->getFullName(), null === $schoolClass ? 'admin école' : 'admin de '.$schoolClass->getLabel()), $schoolClass);
        $this->em->flush();

        $io->success(sprintf('%s is now %s. Sign in on the site with this address.', $email, null === $schoolClass ? 'school admin' : 'admin of '.$schoolClass->getLabel()));

        return Command::SUCCESS;
    }
}
