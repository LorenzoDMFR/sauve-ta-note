<?php

namespace App\Repository;

use App\Entity\SessionReport;
use App\Report\SessionCriteria;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Enum\RequestStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TutoringRequest> */
class TutoringRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TutoringRequest::class);
    }

    public function countAccepted(User $tutor, TutoringSlot $slot): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.tutor = :tutor')
            ->andWhere('r.slot = :slot')
            ->andWhere('r.status = :accepted')
            ->setParameter('tutor', $tutor)
            ->setParameter('slot', $slot)
            ->setParameter('accepted', RequestStatus::Accepted)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** The active request this user made as a tutee on this slot, if any. */
    public function findActiveAsTutee(User $tutee, TutoringSlot $slot): ?TutoringRequest
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.tutee = :tutee')
            ->andWhere('r.slot = :slot')
            ->andWhere('r.status IN (:active)')
            ->setParameter('tutee', $tutee)
            ->setParameter('slot', $slot)
            ->setParameter('active', RequestStatus::ACTIVE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<TutoringRequest> active requests addressed to this tutor on this slot */
    public function findActiveForTutorOnSlot(User $tutor, TutoringSlot $slot): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.tutor = :tutor')
            ->andWhere('r.slot = :slot')
            ->andWhere('r.status IN (:active)')
            ->setParameter('tutor', $tutor)
            ->setParameter('slot', $slot)
            ->setParameter('active', RequestStatus::ACTIVE)
            ->orderBy('r.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function isAcceptedTutorOn(User $user, TutoringSlot $slot): bool
    {
        return $this->countAccepted($user, $slot) > 0;
    }

    /** @return list<TutoringRequest> */
    public function findPendingForTutorOnSlot(User $tutor, TutoringSlot $slot): array
    {
        return $this->findBy(['tutor' => $tutor, 'slot' => $slot, 'status' => RequestStatus::Pending], ['createdAt' => 'ASC']);
    }

    /** @return list<TutoringRequest> */
    public function findActiveBySlot(TutoringSlot $slot): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.slot = :slot')
            ->andWhere('r.status IN (:active)')
            ->setParameter('slot', $slot)
            ->setParameter('active', RequestStatus::ACTIVE)
            ->getQuery()
            ->getResult();
    }

    /** @return list<TutoringRequest> requests addressed to this tutor, newest slot first */
    public function findReceived(User $tutor): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')->addSelect('s')
            ->join('r.tutee', 't')->addSelect('t')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->andWhere('r.tutor = :tutor')
            ->setParameter('tutor', $tutor)
            ->orderBy('s.startAt', 'DESC')
            ->addOrderBy('r.createdAt', 'ASC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();
    }

    /** @return list<TutoringRequest> */
    public function findSent(User $tutee): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')->addSelect('s')
            ->join('r.tutor', 't')->addSelect('t')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->andWhere('r.tutee = :tutee')
            ->setParameter('tutee', $tutee)
            ->orderBy('s.startAt', 'DESC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();
    }

    public function countPendingReceived(User $tutor, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->join('r.slot', 's')
            ->andWhere('r.tutor = :tutor')
            ->andWhere('r.status = :pending')
            ->andWhere('s.startAt > :now')
            ->setParameter('tutor', $tutor)
            ->setParameter('pending', RequestStatus::Pending)
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<TutoringRequest> upcoming accepted sessions of this user (tutee or tutor) */
    public function findUpcomingSessions(User $user, \DateTimeImmutable $now, int $limit = 5): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')->addSelect('s')
            ->andWhere('r.tutee = :user OR r.tutor = :user')
            ->andWhere('r.status = :accepted')
            ->andWhere('s.endAt > :now')
            ->setParameter('user', $user)
            ->setParameter('accepted', RequestStatus::Accepted)
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<TutoringSlot> $slots
     *
     * @return list<TutoringRequest> active requests of this user (either side) on these slots
     */
    public function findActiveForUserOnSlots(User $user, array $slots): array
    {
        if ([] === $slots) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->andWhere('r.slot IN (:slots)')
            ->andWhere('r.tutee = :user OR r.tutor = :user')
            ->andWhere('r.status IN (:active)')
            ->setParameter('slots', $slots)
            ->setParameter('user', $user)
            ->setParameter('active', RequestStatus::ACTIVE)
            ->getQuery()
            ->getResult();
    }

    /** @return list<TutoringRequest> pending requests whose slot starts before $limit */
    public function findPendingStartingBefore(\DateTimeImmutable $limit): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')
            ->andWhere('r.status = :pending')
            ->andWhere('s.startAt <= :limit')
            ->setParameter('pending', RequestStatus::Pending)
            ->setParameter('limit', $limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<TutoringRequest> pending requests whose slot starts between $now and $limit, soonest first */
    public function findUnansweredSoon(\DateTimeImmutable $now, \DateTimeImmutable $limit): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')->addSelect('s')
            ->join('r.tutor', 'tutor')->addSelect('tutor')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->andWhere('r.status = :pending')
            ->andWhere('s.startAt > :now')
            ->andWhere('s.startAt <= :limit')
            ->andWhere('s.cancelledAt IS NULL')
            ->setParameter('pending', RequestStatus::Pending)
            ->setParameter('now', $now)
            ->setParameter('limit', $limit)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function completeEndedBefore(\DateTimeImmutable $now): int
    {
        $ids = $this->createQueryBuilder('r')
            ->select('r.id')
            ->join('r.slot', 's')
            ->andWhere('r.status = :accepted')
            ->andWhere('s.endAt <= :now')
            ->setParameter('accepted', RequestStatus::Accepted)
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $ids) {
            return 0;
        }

        return $this->createQueryBuilder('r')
            ->update()
            ->set('r.status', ':done')
            ->andWhere('r.id IN (:ids)')
            ->setParameter('done', RequestStatus::Done)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /**
     * Sessions that took place: accepted or done, slot over and not deleted,
     * matching the criteria (classes, dates, subject, tutor, tutee).
     *
     * @return list<TutoringRequest> newest first, with slot, subject, tutor, tutee and asked notions loaded
     */
    public function findPastSessions(\DateTimeImmutable $now, SessionCriteria $c): array
    {
        $qb = $this->withDetails($this->pastSessions($now))
            ->orderBy('s.startAt', 'DESC')
            ->addOrderBy('tutee.lastName', 'ASC');
        if (null !== $c->classIds) {
            $qb->andWhere([] === $c->classIds ? '1 = 0' : 'IDENTITY(s.schoolClass) IN (:classes)');
            if ([] !== $c->classIds) {
                $qb->setParameter('classes', $c->classIds);
            }
        }
        if (null !== $c->from) {
            $qb->andWhere('s.startAt >= :from')->setParameter('from', $c->from);
        }
        if (null !== $c->to) {
            $qb->andWhere('s.startAt < :to')->setParameter('to', $c->to);
        }
        foreach (['subject' => $c->subjectId, 'tutor' => $c->tutorId, 'tutee' => $c->tuteeId] as $field => $id) {
            if (null !== $id) {
                $qb->andWhere(sprintf('IDENTITY(r.%s) = :%s', $field, $field))->setParameter($field, $id);
            }
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<TutoringRequest> those requests, with slot, subject, people and asked notions loaded
     */
    public function findWithDetails(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->withDetails($this->createQueryBuilder('r')->join('r.slot', 's')->addSelect('s'))
            ->andWhere('r.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    private function withDetails(\Doctrine\ORM\QueryBuilder $qb): \Doctrine\ORM\QueryBuilder
    {
        return $qb
            ->join('r.tutor', 'tutor')->addSelect('tutor')
            ->join('r.tutee', 'tutee')->addSelect('tutee')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->leftJoin('r.notions', 'asked')->addSelect('asked');
    }

    /** @return list<TutoringRequest> past sessions of this tutor that have no report yet, oldest first */
    public function findReportsToFill(User $tutor, \DateTimeImmutable $now): array
    {
        return $this->withoutReport($this->pastSessions($now))
            ->join('r.tutee', 'tutee')->addSelect('tutee')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->andWhere('r.tutor = :tutor')
            ->setParameter('tutor', $tutor)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countReportsToFill(User $tutor, \DateTimeImmutable $now): int
    {
        return (int) $this->withoutReport($this->pastSessions($now))
            ->select('COUNT(r.id)')
            ->andWhere('r.tutor = :tutor')
            ->setParameter('tutor', $tutor)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Missing reports a tutor should be reminded of: sessions over for less
     * than $maxAge, without report, with fewer than $maxReminders emails sent.
     *
     * @return list<TutoringRequest>
     */
    public function findMissingReports(\DateTimeImmutable $now, \DateTimeImmutable $maxAge, int $maxReminders): array
    {
        return $this->withoutReport($this->pastSessions($now))
            ->join('r.tutor', 'tutor')->addSelect('tutor')
            ->join('r.tutee', 'tutee')->addSelect('tutee')
            ->join('r.subject', 'sub')->addSelect('sub')
            ->andWhere('s.endAt >= :maxAge')
            ->andWhere('r.reportReminders < :max')
            ->setParameter('maxAge', $maxAge)
            ->setParameter('max', $maxReminders)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private function pastSessions(\DateTimeImmutable $now): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->join('r.slot', 's')->addSelect('s')
            ->andWhere('r.status IN (:held)')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.endAt <= :now')
            ->setParameter('held', [RequestStatus::Accepted, RequestStatus::Done])
            ->setParameter('now', $now);
    }

    private function withoutReport(\Doctrine\ORM\QueryBuilder $qb): \Doctrine\ORM\QueryBuilder
    {
        return $qb->leftJoin(SessionReport::class, 'rep', 'WITH', 'rep.request = r')->andWhere('rep.id IS NULL');
    }

    public function purgeOlderThan(\DateTimeImmutable $limit): int
    {
        $ids = $this->createQueryBuilder('r')
            ->select('r.id')
            ->join('r.slot', 's')
            ->andWhere('s.endAt < :limit')
            ->setParameter('limit', $limit)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $ids) {
            return 0;
        }

        return $this->createQueryBuilder('r')->delete()->andWhere('r.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
    }
}
