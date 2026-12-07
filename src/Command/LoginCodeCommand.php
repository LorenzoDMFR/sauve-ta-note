<?php

namespace App\Command;

use App\Auth\LoginCodeManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prints a login code instead of emailing it (server access only).
 * Usage: type your address on the site, then run this command and type the code shown.
 */
#[AsCommand(name: 'app:login-code', description: 'Shows a valid login code for an allowed address, without sending an email')]
final class LoginCodeCommand
{
    public function __construct(private readonly LoginCodeManager $codes)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('School email address')] string $email): int
    {
        $code = $this->codes->issueWithoutEmail($email);
        if (null === $code) {
            $io->error('This address is not allowed (school domain + class list).');

            return Command::FAILURE;
        }
        $io->success(sprintf('Code for %s: %s (valid 10 minutes)', $email, $code));

        return Command::SUCCESS;
    }
}
