<?php

namespace App\Tutoring;

use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Enum\RequestStatus;
use Doctrine\ORM\EntityManagerInterface;

/** Finds the tutors who can still be asked on a slot. */
final class TutorFinder
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Tutors of the slot's class, teaching the subject (or any subject when null),
     * who are active, not paused, not unavailable on the slot and not themselves tutees on it.
     * Full tutors are kept (seatsLeft = 0) so the page can show "Complet".
     *
     * @return list<array{tutor: User, seatsLeft: int}>
     */
    public function tutorsFor(TutoringSlot $slot, ?Subject $subject = null, ?User $exclude = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->join('u.tutorSubjects', 's')
            ->andWhere('u.schoolClass = :class')
            ->andWhere('s.schoolClass = :class')
            ->andWhere('u.isActive = true')
            ->andWhere('u.isPaused = false')
            ->andWhere('s.isActive = true')
            ->andWhere(':slot NOT MEMBER OF u.unavailableSlots')
            ->andWhere(sprintf(
                'NOT EXISTS (SELECT r2.id FROM %s r2 WHERE r2.tutee = u AND r2.slot = :slot AND r2.status IN (:active))',
                TutoringRequest::class,
            ))
            ->setParameter('slot', $slot)
            ->setParameter('class', $slot->getSchoolClass())
            ->setParameter('active', RequestStatus::ACTIVE)
            ->orderBy('u.firstName', 'ASC')
            ->addOrderBy('u.lastName', 'ASC');

        if (null !== $subject) {
            $qb->andWhere('s = :subject')->setParameter('subject', $subject);
        }
        if (null !== $exclude && null !== $exclude->getId()) {
            $qb->andWhere('u != :exclude')->setParameter('exclude', $exclude);
        }

        /** @var list<User> $tutors */
        $tutors = $qb->getQuery()->getResult();
        if ([] === $tutors) {
            return [];
        }

        $accepted = $this->acceptedCountByTutor($slot);
        $result = [];
        foreach ($tutors as $tutor) {
            $result[] = [
                'tutor' => $tutor,
                'seatsLeft' => max(0, $tutor->getSeatsPerSlot() - ($accepted[$tutor->getId()] ?? 0)),
            ];
        }

        return $result;
    }

    public function countWithSeatsLeft(TutoringSlot $slot, ?User $exclude = null): int
    {
        return count(array_filter(
            $this->tutorsFor($slot, null, $exclude),
            static fn (array $row): bool => $row['seatsLeft'] > 0,
        ));
    }

    /** @return array<int, int> tutor id => accepted requests on the slot */
    private function acceptedCountByTutor(TutoringSlot $slot): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(r.tutor) AS tutorId, COUNT(r.id) AS total')
            ->from(TutoringRequest::class, 'r')
            ->andWhere('r.slot = :slot')
            ->andWhere('r.status = :accepted')
            ->groupBy('r.tutor')
            ->setParameter('slot', $slot)
            ->setParameter('accepted', RequestStatus::Accepted)
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['tutorId']] = (int) $row['total'];
        }

        return $counts;
    }
}
