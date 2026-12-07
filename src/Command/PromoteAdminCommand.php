<?php

namespace App\Command;

use App\Auth\EmailPolicy;
use App\Entity\AllowedEmail;
use App\Entity\User;
use App\Repository\AllowedEmailRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Creates the first admin: php bin/console app:admin:promote prenom.nom@isen-ouest.yncrea.fr */
#[AsCommand(name: 'app:admin:promote', description: 'Makes an address admin (creates the account and allows the address if needed)')]
final class PromoteAdminCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AllowedEmailRepository $allowed,
        private readonly EmailPolicy $policy,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('School email address')] string $email): int
    {
        $email = EmailPolicy::normalize($email);
        if (!$this->policy->hasSchoolDomain($email)) {
            $io->error('The address must end with @'.$this->policy->getDomain());

            return Command::INVALID;
        }

        if (!$this->allowed->contains($email)) {
            $this->em->persist(new AllowedEmail($email));
        }
        $user = $this->users->findOneByEmail($email) ?? new User($email);
        $user->setIsAdmin(true)->setIsActive(true);
        $this->em->persist($user);
        $this->em->flush();

        $io->success($email.' is now admin. Sign in on the site with this address.');

        return Command::SUCCESS;
    }
}
