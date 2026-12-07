<?php

namespace App\Auth;

use App\Repository\AllowedEmailRepository;
use App\Repository\UserRepository;

/** Who may sign in: school addresses only, and (when enabled) the class list. */
final class EmailPolicy
{
    public function __construct(
        private readonly AllowedEmailRepository $allowedEmails,
        private readonly UserRepository $users,
        private readonly string $allowedEmailDomain,
        private readonly bool $allowlistEnabled,
    ) {
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function hasSchoolDomain(string $email): bool
    {
        $email = self::normalize($email);

        return false !== filter_var($email, FILTER_VALIDATE_EMAIL)
            && str_ends_with($email, '@'.mb_strtolower($this->allowedEmailDomain));
    }

    public function isAllowed(string $email): bool
    {
        $email = self::normalize($email);
        if (!$this->hasSchoolDomain($email)) {
            return false;
        }

        $user = $this->users->findOneByEmail($email);
        if (null !== $user) {
            return $user->isActive();
        }

        return !$this->allowlistEnabled || $this->allowedEmails->contains($email);
    }

    public function getDomain(): string
    {
        return $this->allowedEmailDomain;
    }
}
