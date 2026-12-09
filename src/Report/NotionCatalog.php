<?php

namespace App\Report;

use App\Audit\AdminLogger;
use App\Entity\Notion;
use App\Entity\Subject;
use App\Entity\User;
use App\Repository\NotionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The shared list of notions of each subject, built by its tutors.
 * Duplicates are refused (same normalized key) and near duplicates need a
 * confirmation, so the list stays clean: one notion, one name.
 */
final class NotionCatalog
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotionRepository $notions,
        private readonly AdminLogger $history,
    ) {
    }

    /** Tutors of the subject and the admins of its class can edit its list. */
    public function canManage(User $user, Subject $subject): bool
    {
        return $user->teaches($subject) || $user->isAdminOf($subject->getSchoolClass());
    }

    /**
     * @throws DuplicateNotionException when the notion already exists (under this name or a close one)
     * @throws SimilarNotionsException  when close notions exist and $confirmed is false
     * @throws ReportException          when the name is invalid or the user cannot edit the list
     */
    public function add(User $user, Subject $subject, string $name, bool $confirmed = false): Notion
    {
        $this->assertCanManage($user, $subject);
        $name = $this->validName($name);

        $existing = $this->notions->findByKey($subject, Notion::normalize($name));
        if (null !== $existing) {
            throw new DuplicateNotionException($existing);
        }
        if (!$confirmed && [] !== $similar = $this->findSimilar($subject, $name)) {
            throw new SimilarNotionsException($name, $similar);
        }

        $notion = new Notion($subject, $name, $user);
        $this->em->persist($notion);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Someone added the same notion at the same moment.
            throw new ReportException('Cette notion vient d’être ajoutée par quelqu’un d’autre.', previous: $e);
        }

        return $notion;
    }

    public function rename(User $user, Notion $notion, string $name): void
    {
        $this->assertCanManage($user, $notion->getSubject());
        $name = $this->validName($name);

        $existing = $this->notions->findByKey($notion->getSubject(), Notion::normalize($name));
        if (null !== $existing && $existing !== $notion) {
            throw new ReportException(sprintf('« %s » existe déjà. Pour regrouper les deux, utilise « Fusionner ».', $existing->getName()));
        }
        $old = $notion->getName();
        $notion->rename($name);
        $this->em->flush();
        $this->history->log('notion.renamed', sprintf('%s : « %s » → « %s »', $notion->getSubject()->getName(), $old, $notion->getName()), $notion->getSubject()->getSchoolClass(), actor: $user);
    }

    /**
     * Moves every report and request of $from to $into, then deletes $from.
     * Used to clean a duplicate written differently ("Pointeur" / "Adresses mémoire").
     */
    public function merge(User $user, Notion $from, Notion $into): void
    {
        $this->assertCanManage($user, $from->getSubject());
        if ($from === $into) {
            throw new ReportException('Choisis une autre notion.');
        }
        if ($from->getSubject() !== $into->getSubject()) {
            throw new ReportException('On ne peut fusionner que deux notions de la même matière.');
        }

        $this->em->wrapInTransaction(function () use ($from, $into, $user): void {
            $db = $this->em->getConnection();
            $params = ['from' => $from->getId(), 'into' => $into->getId()];
            // A report (or request) that had both keeps a single link.
            foreach (['session_report_notion' => 'session_report_id', 'tutoring_request_notion' => 'tutoring_request_id'] as $table => $owner) {
                $db->executeStatement(
                    "INSERT INTO $table ($owner, notion_id)
                     SELECT $owner, :into FROM $table WHERE notion_id = :from
                     ON CONFLICT DO NOTHING",
                    $params,
                );
                $db->executeStatement("DELETE FROM $table WHERE notion_id = :from", ['from' => $from->getId()]);
            }
            $this->history->record('notion.merged', sprintf('%s : « %s » fusionnée dans « %s »', $from->getSubject()->getName(), $from->getName(), $into->getName()), $from->getSubject()->getSchoolClass(), actor: $user);
            $this->em->remove($from);
            $this->em->flush();
        });
    }

    /** A notion used in reports or requests is archived (hidden from the choices), an unused one is deleted. */
    public function remove(User $user, Notion $notion): bool
    {
        $this->assertCanManage($user, $notion->getSubject());
        $label = sprintf('%s : « %s »', $notion->getSubject()->getName(), $notion->getName());
        if ($this->notions->countUsage($notion) > 0) {
            $notion->setArchived(true);
            $this->em->flush();
            $this->history->log('notion.archived', $label, $notion->getSubject()->getSchoolClass(), actor: $user);

            return false;
        }
        $this->history->record('notion.deleted', $label, $notion->getSubject()->getSchoolClass(), actor: $user);
        $this->em->remove($notion);
        $this->em->flush();

        return true;
    }

    public function restore(User $user, Notion $notion): void
    {
        $this->assertCanManage($user, $notion->getSubject());
        $notion->setArchived(false);
        $this->em->flush();
        $this->history->log('notion.restored', sprintf('%s : « %s »', $notion->getSubject()->getName(), $notion->getName()), $notion->getSubject()->getSchoolClass(), actor: $user);
    }

    /**
     * Notions whose key is close to this name: a typo away, the same words
     * in another order, or one containing the other.
     *
     * @return list<Notion>
     */
    public function findSimilar(Subject $subject, string $name, ?Notion $except = null): array
    {
        $key = Notion::normalize($name);
        $words = explode(' ', $key);
        $similar = [];
        foreach ($this->notions->findActiveBySubject($subject) as $notion) {
            if ($notion === $except) {
                continue;
            }
            $other = $notion->getNormalizedKey();
            $otherWords = explode(' ', $other);
            $typo = min(strlen($key), strlen($other)) >= 4 && levenshtein($key, $other) <= (strlen($key) >= 10 ? 2 : 1);
            $contained = [] === array_diff($words, $otherWords) || [] === array_diff($otherWords, $words);
            if ($typo || $contained) {
                $similar[] = $notion;
            }
        }

        return $similar;
    }

    private function validName(string $name): string
    {
        $name = Notion::clean($name);
        $length = mb_strlen($name);
        if ($length < Notion::NAME_MIN || $length > Notion::NAME_MAX) {
            throw new ReportException(sprintf('Le nom d’une notion fait entre %d et %d caractères.', Notion::NAME_MIN, Notion::NAME_MAX));
        }

        return $name;
    }

    private function assertCanManage(User $user, Subject $subject): void
    {
        if (!$this->canManage($user, $subject)) {
            throw new ReportException(sprintf('Seuls les tuteurs de %s peuvent modifier sa liste de notions.', $subject->getName()));
        }
    }
}
