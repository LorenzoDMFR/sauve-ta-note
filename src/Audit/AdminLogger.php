<?php

namespace App\Audit;

use App\Entity\AdminLog;
use App\Entity\SchoolClass;
use App\Entity\TutoringSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Writes the admin history: every action that changes shared data
 * (slots, classes, accounts, lists, notions) or exports personal data.
 */
final class AdminLogger
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /**
     * Records an action and saves it at once.
     *
     * @param array<string, mixed> $details
     */
    public function log(string $action, string $summary, ?SchoolClass $schoolClass = null, array $details = [], ?User $actor = null): void
    {
        $this->record($action, $summary, $schoolClass, $details, $actor);
        $this->em->flush();
    }

    /**
     * Records an action, saved with the next flush (same transaction as the change itself).
     *
     * @param array<string, mixed> $details
     */
    public function record(string $action, string $summary, ?SchoolClass $schoolClass = null, array $details = [], ?User $actor = null): void
    {
        if (null === $actor) {
            $user = $this->security->getUser();
            $actor = $user instanceof User ? $user : null;
        }
        $this->em->persist(new AdminLog($actor, $action, $summary, $schoolClass, $details, $this->clock->now()));
    }

    /** "jeu. 26 nov. 17h00–18h00" in school time. */
    public function slotLabel(TutoringSlot $slot): string
    {
        $tz = new \DateTimeZone($this->appTimezone);
        $day = (new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, null, 'EEE d MMM'))->format($slot->getStartAt());

        return sprintf('%s %s–%s', $day, $slot->getStartAt()->setTimezone($tz)->format('G\hi'), $slot->getEndAt()->setTimezone($tz)->format('G\hi'));
    }
}
