<?php

namespace App\Tests\Integration;

use App\Entity\Notion;
use App\Report\DuplicateNotionException;
use App\Report\NotionCatalog;
use App\Report\ReportException;
use App\Report\ReportService;
use App\Report\SimilarNotionsException;
use App\Repository\NotionRepository;

final class NotionCatalogTest extends ReportTestCase
{
    public function testTheSameNotionWrittenDifferentlyIsRefused(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $catalog = $this->service(NotionCatalog::class);
        $first = $catalog->add($lea, $c, 'Listes chaînées');

        try {
            $catalog->add($lea, $c, 'la liste chainee');
            self::fail('duplicate accepted');
        } catch (DuplicateNotionException $e) {
            self::assertSame($first, $e->existing, 'the existing notion is given back, to be picked instead');
        }
    }

    public function testACloseNotionNeedsAConfirmation(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $catalog = $this->service(NotionCatalog::class);
        $pointeurs = $catalog->add($lea, $c, 'Pointeurs');

        foreach (['Poiteurs' => 'typo', 'Pointeurs de fonction' => 'contains it'] as $name => $why) {
            try {
                $catalog->add($lea, $c, $name);
                self::fail("no warning for $name ($why)");
            } catch (SimilarNotionsException $e) {
                self::assertSame([$pointeurs], $e->similar, $why);
            }
        }

        $catalog->add($lea, $c, 'Pointeurs de fonction', confirmed: true);
        self::assertCount(2, $this->service(NotionRepository::class)->findActiveBySubject($c));
        self::assertSame([], $catalog->findSimilar($c, 'Fichiers'), 'an unrelated notion is not close');
    }

    public function testOnlyTutorsOfTheSubjectAndAdminsEditItsList(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $admin = $this->user('admin.prof', admin: true);
        $catalog = $this->service(NotionCatalog::class);

        $catalog->add($admin, $maths, 'Intégrales');
        $this->expectException(ReportException::class);
        $catalog->add($lea, $maths, 'Suites');
    }

    public function testMergingMovesTheReportsThenDeletesTheDuplicate(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $keep = $this->notion($c, 'Pointeurs');
        $duplicate = $this->notion($c, 'Adresses mémoire');
        $other = $this->notion($c, 'Fichiers');
        $slot = $this->slot('2026-11-23 17:00');
        $reports = $this->service(ReportService::class);
        $a = $reports->save($lea, $this->session($slot, $c, $tom, $lea), false, 60, [$duplicate], null, null);
        $b = $reports->save($lea, $this->session($slot, $c, $ines, $lea), false, 60, [$keep, $duplicate, $other], null, null);
        $duplicateId = $duplicate->getId();

        $this->service(NotionCatalog::class)->merge($lea, $duplicate, $keep);
        $this->em->clear();

        self::assertNull($this->em->find(Notion::class, $duplicateId));
        $names = static fn ($report): array => array_map(static fn (Notion $n): string => $n->getName(), $report->getNotions()->toArray());
        self::assertSame(['Pointeurs'], $names($this->em->find($a::class, $a->getId())));
        self::assertSame(['Fichiers', 'Pointeurs'], $names($this->em->find($b::class, $b->getId())), 'a report that had both keeps one');
    }

    public function testAUsedNotionIsArchivedAndAnUnusedOneDeleted(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $used = $this->notion($c, 'Pointeurs');
        $unused = $this->notion($c, 'Fichiers');
        $this->service(ReportService::class)->save($lea, $this->session($this->slot('2026-11-23 17:00'), $c, $this->user('tom.bernard'), $lea), false, 60, [$used], null, null);
        $catalog = $this->service(NotionCatalog::class);

        self::assertFalse($catalog->remove($lea, $used));
        self::assertTrue($used->isArchived(), 'kept on the reports, hidden from the choices');
        self::assertTrue($catalog->remove($lea, $unused));
        self::assertSame([], $this->service(NotionRepository::class)->findActiveBySubject($c));
    }

    public function testRenamingOntoAnExistingNotionIsRefused(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $this->notion($c, 'Pointeurs');
        $other = $this->notion($c, 'Adresses');
        $catalog = $this->service(NotionCatalog::class);

        $catalog->rename($lea, $other, 'Adresses mémoire');
        self::assertSame('Adresses mémoire', $other->getName());
        $this->expectExceptionMessage('« Pointeurs » existe déjà');
        $catalog->rename($lea, $other, 'pointeur');
    }
}
