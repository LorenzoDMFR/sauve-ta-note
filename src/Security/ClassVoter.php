<?php

namespace App\Security;

use App\Entity\SchoolClass;
use App\Entity\TutoringRequest;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * CLASS_MANAGE: can this admin manage this element? Yes when it belongs to a
 * class the admin manages (school admins manage every class). Used by the
 * admin screens for each line, each detail page and each edit.
 *
 * @extends Voter<string, object>
 */
final class ClassVoter extends Voter
{
    public const MANAGE = 'CLASS_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE === $attribute && is_object($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $admin = $token->getUser();
        if (!$admin instanceof User || !$admin->isActive()) {
            return false;
        }
        if ($admin->isAdmin()) {
            return true;
        }

        return match (true) {
            $subject instanceof SchoolClass => $admin->isAdminOf($subject),
            $subject instanceof TutoringRequest => $admin->isAdminOf($subject->getSlot()->getSchoolClass()),
            // A user is managed through their class; a class admin never edits a staff account (no class).
            method_exists($subject, 'getSchoolClass') => $admin->isAdminOf($subject->getSchoolClass()),
            default => false,
        };
    }
}
