<?php

namespace App\Tests\Integration;

use App\Entity\CalendarEvent;
use App\Entity\SyncStatus;
use App\Planning\IcsFetcher;
use App\Planning\PlanningSynchronizer;

final class PlanningSynchronizerTest extends IntegrationTestCase
{
    public function testImportsTheFeedAndFlagsOnlyRealConflicts(): void
    {
        $this->user('lea.martin', admin: true);
        // Created from the "Réunion" of Tuesday 24/11 16:30-17:30: not a conflict.
        $fromEvent = $this->slot('2026-11-24 16:30', fromEvent: true);
        // Created on a "free" range that has exactly the times of a course (Fri 27/11 15:15-16:45): conflict.
        $sameTimesAsCourse = $this->slot('2026-11-27 15:15', 90);
        // Thursday 26/11 15:00-16:00 overlaps the probability tutorial (15:15-16:45): conflict.
        $clash = $this->slot('2026-11-26 15:00');
        // Thursday 26/11 17:00-18:00: free.
        $free = $this->slot('2026-11-26 17:00');

        $result = $this->service(PlanningSynchronizer::class)->sync();

        self::assertTrue($result->success);
        self::assertSame(64, $result->eventCount);
        self::assertSame(64, $this->em->getRepository(CalendarEvent::class)->count([]));
        self::assertFalse($fromEvent->hasConflict());
        self::assertTrue($clash->hasConflict());
        self::assertStringContainsString('15h15', (string) $clash->getConflictNote());
        self::assertFalse($free->hasConflict());
        self::assertTrue($sameTimesAsCourse->hasConflict());
        self::assertSame(2, $result->newConflicts);
        self::assertEmailCount(2); // the admin, once per conflict

        // A second sync changes nothing and sends no new email.
        $again = $this->service(PlanningSynchronizer::class)->sync();
        self::assertSame(0, $again->newConflicts);
    }

    public function testTheSecretFeedAddressIsHiddenInErrors(): void
    {
        $fetcher = new IcsFetcher(self::getContainer()->get('http_client'), 'https://web.isen-ouest.fr/ICS/123456.ics');

        self::assertSame('HTTP 404 returned for "https://web.isen-ouest.fr/…".', $fetcher->redact('HTTP 404 returned for "https://web.isen-ouest.fr/ICS/123456.ics".'));
    }

    public function testAFailingFeedKeepsTheLastTimetable(): void
    {
        $synchronizer = $this->service(PlanningSynchronizer::class);
        self::assertTrue($synchronizer->sync()->success);

        // Same service graph, but a broken feed address.
        $broken = new PlanningSynchronizer(
            new IcsFetcher(self::getContainer()->get('http_client'), 'file:///nowhere/missing.ics'),
            $this->service(\App\Planning\IcsParser::class),
            $this->em,
            $this->service(\App\Repository\CalendarEventRepository::class),
            $this->service(\App\Repository\TutoringSlotRepository::class),
            $this->service(\App\Repository\SyncStatusRepository::class),
            $this->service(\App\Mail\AppMailer::class),
            self::getContainer()->get('clock'),
            self::getContainer()->get('logger'),
        );
        $result = $broken->sync();

        self::assertFalse($result->success);
        self::assertSame(64, $this->em->getRepository(CalendarEvent::class)->count([]), 'data kept');
        self::assertSame(1, $this->em->find(SyncStatus::class, SyncStatus::ID)->getFailedAttempts());
    }
}
