<?php

namespace App\Twig;

use App\Entity\SchoolClass;
use App\Entity\User;
use App\Repository\TutoringRequestRepository;
use App\School\ClassContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/** Twig helpers used by the layout. */
final class AppExtension
{
    private ?int $pendingCount = null;
    private ?int $reportsCount = null;

    public function __construct(
        private readonly Security $security,
        private readonly TutoringRequestRepository $requests,
        private readonly ClockInterface $clock,
        private readonly ClassContext $classes,
    ) {
    }

    /** The class shown on the pages (see ClassContext). */
    #[AsTwigFunction('current_class')]
    public function currentClass(): ?SchoolClass
    {
        return $this->classes->current();
    }

    /** @return list<SchoolClass> classes the connected person can switch to */
    #[AsTwigFunction('available_classes')]
    public function availableClasses(): array
    {
        return $this->classes->available();
    }

    /** Number shown on the "Demandes" tab: requests waiting for my answer. */
    #[AsTwigFunction('pending_received_count')]
    public function pendingReceivedCount(): int
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return 0;
        }

        return $this->pendingCount ??= $this->requests->countPendingReceived($user, $this->clock->now());
    }

    /** Number shown on the "Fiches" tab: reports I must fill as a tutor. */
    #[AsTwigFunction('reports_to_fill_count')]
    public function reportsToFillCount(): int
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return 0;
        }

        return $this->reportsCount ??= $this->requests->countReportsToFill($user, $this->clock->now());
    }

    /** 90 gives "1 h 30", 45 gives "45 min", 120 gives "2 h". */
    #[AsTwigFilter('duration')]
    public static function duration(int|float|null $minutes): string
    {
        $minutes = (int) round((float) $minutes);
        if ($minutes < 60) {
            return $minutes.' min';
        }
        $rest = $minutes % 60;

        return intdiv($minutes, 60).' h'.($rest > 0 ? ' '.str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }
}
