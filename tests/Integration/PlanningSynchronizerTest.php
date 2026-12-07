<?php

namespace App\Tests\Integration;

use App\Entity\CalendarEvent;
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

        $result = $this->service(PlanningSynchronizer::class)->sync($this->defaultClass());

        self::assertTrue($result->success);
        self::assertSame(64, $result->eventCount);
        self::assertSame(64, $this->em->getRepository(CalendarEvent::class)->count([]));
        self::assertFalse($fromEvent->hasConflict());
        self::assertTrue($clash->hasConflict());
        self::assertStringContainsString('15h15', (string) $clash->getConflictNote());
        self::assertFalse($free->hasConflict());
        self::assertTrue($sameTimesAsCourse->hasConflict());
        self::assertSame(2, $result->newConflicts);
        self::assertEmailCount(2); // the school admin (the class has no admin), once per conflict

        // A second sync changes nothing and sends no new email.
        $again = $this->service(PlanningSynchronizer::class)->sync($this->defaultClass());
        self::assertSame(0, $again->newConflicts);
    }

    public function testEachClassHasItsOwnTimetableAndConflicts(): void
    {
        $fisa3c = $this->defaultClass();
        $fisa3a = $this->schoolClass('FISA3A');
        $this->user('nina.prigent', adminOf: [$fisa3a], class: $fisa3a);
        $clashInA = $this->slot('2026-11-26 15:00', class: $fisa3a);
        $slotInC = $this->slot('2026-11-26 15:00', class: $fisa3c); // same time, other class: allowed

        $results = $this->service(PlanningSynchronizer::class)->syncAll();

        self::assertCount(2, $results, 'every class with a feed');
        $events = $this->em->getRepository(CalendarEvent::class);
        self::assertSame(64, $events->count(['schoolClass' => $fisa3a]));
        self::assertSame(64, $events->count(['schoolClass' => $fisa3c]));
        self::assertTrue($clashInA->hasConflict());
        self::assertTrue($slotInC->hasConflict());
        // FISA3A has an admin: the conflict email goes to her, not to the school admins.
        self::assertEmailAddressContains(self::getMailerMessage(0), 'To', 'nina.prigent@isen-ouest.yncrea.fr');

        // Re-reading one class never touches the other one.
        $fisa3a->setPlanningIcsUrl('file:///nowhere/missing.ics');
        self::assertFalse($this->service(PlanningSynchronizer::class)->sync($fisa3a)->success);
        self::assertTrue($this->service(PlanningSynchronizer::class)->sync($fisa3c)->success);
        self::assertSame(64, $events->count(['schoolClass' => $fisa3a]), 'last timetable of FISA3A kept');
        self::assertSame(1, $fisa3a->getSync()->getFailedAttempts());
        self::assertSame(0, $fisa3c->getSync()->getFailedAttempts());
    }

    public function testTheSecretFeedAddressIsHiddenInErrors(): void
    {
        $fetcher = new IcsFetcher(self::getContainer()->get('http_client'), 'test');

        self::assertSame(
            'HTTP 404 returned for "https://web.isen-ouest.fr/…".',
            $fetcher->redact('HTTP 404 returned for "https://web.isen-ouest.fr/ICS/123456.ics".', 'https://web.isen-ouest.fr/ICS/123456.ics'),
        );
    }

    public function testLocalFilesAreRefusedInProduction(): void
    {
        $fetcher = new IcsFetcher(self::getContainer()->get('http_client'), 'prod');

        $this->expectExceptionMessage('https://');
        $fetcher->fetch('file:///etc/passwd');
    }

    public function testAFailingFeedKeepsTheLastTimetable(): void
    {
        $class = $this->defaultClass();
        $synchronizer = $this->service(PlanningSynchronizer::class);
        self::assertTrue($synchronizer->sync($class)->success);

        $class->setPlanningIcsUrl('file:///nowhere/missing.ics');
        $result = $synchronizer->sync($class);

        self::assertFalse($result->success);
        self::assertSame(64, $this->em->getRepository(CalendarEvent::class)->count([]), 'data kept');
        self::assertSame(1, $class->getSync()->getFailedAttempts());
    }
}
