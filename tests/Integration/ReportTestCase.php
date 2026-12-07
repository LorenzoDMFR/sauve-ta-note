<?php

namespace App\Tests\Integration;

use App\Entity\Notion;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;

/** Helpers to build past sessions and notions. Now = Tuesday 24/11/2026, 11:00 in Paris. */
abstract class ReportTestCase extends IntegrationTestCase
{
    /** A session that took place (accepted, or done when $done). */
    protected function session(TutoringSlot $slot, Subject $subject, User $tutee, User $tutor, bool $done = false): TutoringRequest
    {
        $request = new TutoringRequest($slot, $subject, $tutee, $tutor, 'Révisions');
        $request->accept(new \DateTimeImmutable(), null);
        if ($done) {
            $request->complete();
        }
        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    protected function notion(Subject $subject, string $name, bool $archived = false): Notion
    {
        $notion = new Notion($subject, $name);
        $notion->setArchived($archived);
        $this->em->persist($notion);
        $this->em->flush();

        return $notion;
    }
}
