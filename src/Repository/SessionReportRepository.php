<?php

namespace App\Repository;

use App\Entity\SessionReport;
use App\Entity\TutoringRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SessionReport> */
class SessionReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SessionReport::class);
    }

    public function findOneByRequest(TutoringRequest $request): ?SessionReport
    {
        return $this->findOneBy(['request' => $request]);
    }

    /**
     * Reports of these requests, with their notions, in one query.
     *
     * @param list<TutoringRequest> $requests
     *
     * @return array<int, SessionReport> request id => report
     */
    public function findByRequests(array $requests): array
    {
        if ([] === $requests) {
            return [];
        }
        $reports = $this->createQueryBuilder('rep')
            ->leftJoin('rep.notions', 'n')->addSelect('n')
            ->andWhere('rep.request IN (:requests)')
            ->setParameter('requests', $requests)
            ->getQuery()
            ->getResult();

        $byRequest = [];
        foreach ($reports as $report) {
            $byRequest[$report->getRequest()->getId()] = $report;
        }

        return $byRequest;
    }
}
