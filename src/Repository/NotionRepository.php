<?php

namespace App\Repository;

use App\Entity\Notion;
use App\Entity\Subject;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Notion> */
class NotionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notion::class);
    }

    /** @return list<Notion> notions offered in the reports, by name */
    public function findActiveBySubject(Subject $subject): array
    {
        return $this->findBy(['subject' => $subject, 'isArchived' => false], ['name' => 'ASC']);
    }

    /** @return list<Notion> every notion of the subject, archived ones last */
    public function findAllBySubject(Subject $subject): array
    {
        return $this->findBy(['subject' => $subject], ['isArchived' => 'ASC', 'name' => 'ASC']);
    }

    public function findByKey(Subject $subject, string $key): ?Notion
    {
        return $this->findOneBy(['subject' => $subject, 'normalizedKey' => $key]);
    }

    /**
     * How many reports use each notion of the subject.
     *
     * @return array<int, int> notion id => number of reports
     */
    public function usageBySubject(Subject $subject): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT n.id, COUNT(srn.session_report_id)
             FROM notion n
             LEFT JOIN session_report_notion srn ON srn.notion_id = n.id
             WHERE n.subject_id = :subject
             GROUP BY n.id',
            ['subject' => $subject->getId()],
        );

        return array_map('intval', $rows);
    }

    /**
     * How many tutoring requests asked for each notion of the subject.
     *
     * @return array<int, int> notion id => number of requests (only notions asked at least once)
     */
    public function requestUsageBySubject(Subject $subject): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT n.id, COUNT(*)
             FROM notion n
             JOIN tutoring_request_notion trn ON trn.notion_id = n.id
             WHERE n.subject_id = :subject
             GROUP BY n.id',
            ['subject' => $subject->getId()],
        );

        return array_map('intval', $rows);
    }

    /** Reports and requests that use this notion: a used notion cannot be deleted, only archived. */
    public function countUsage(Notion $notion): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT (SELECT COUNT(*) FROM session_report_notion WHERE notion_id = :id)
                  + (SELECT COUNT(*) FROM tutoring_request_notion WHERE notion_id = :id)',
            ['id' => $notion->getId()],
        );
    }
}
