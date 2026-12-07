<?php

namespace App\Tests\Integration;

use App\Entity\TutoringRequest;
use App\Report\NotionCatalog;
use App\Tutoring\RequestService;
use App\Tutoring\TutoringException;

/** The notions a tutee picks when booking a tutor. */
final class BookingNotionsTest extends ReportTestCase
{
    public function testTheRequestKeepsTheNotionsAndTheMessageBecomesOptional(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $pointers = $this->notion($c, 'Pointeurs');
        $lists = $this->notion($c, 'Listes chaînées');

        $request = $this->service(RequestService::class)->create($tom, $this->slot('2026-11-25 17:00'), $c, $lea, '  ', [$lists, $pointers, $lists]);

        $this->em->clear();
        $saved = $this->em->find(TutoringRequest::class, $request->getId());
        self::assertSame(['Listes chaînées', 'Pointeurs'], array_map(static fn ($n) => $n->getName(), $saved->getNotions()->toArray()), 'stored once each, by name');
        self::assertSame('', $saved->getMessage());
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), 'Listes chaînées');
    }

    public function testNotionRules(): void
    {
        $c = $this->subject('Langage C');
        $maths = $this->subject('Mathématiques');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $service = $this->service(RequestService::class);
        $integrals = $this->notion($maths, 'Intégrales');
        $old = $this->notion($c, 'Ancienne notion', archived: true);
        $six = array_map(fn (string $name) => $this->notion($c, $name), ['Pointeurs', 'Structures', 'Fichiers', 'Tableaux', 'Récursivité', 'Listes chaînées']);

        $refused = [
            'notion of another subject' => fn () => $service->create($tom, $this->slot('2026-11-25 17:00'), $c, $lea, 'Aide', [$integrals]),
            'archived notion' => fn () => $service->create($tom, $this->slot('2026-11-26 17:00'), $c, $lea, 'Aide', [$old]),
            'more than 5 notions' => fn () => $service->create($tom, $this->slot('2026-11-27 17:00'), $c, $lea, 'Aide', $six),
            'neither notion nor message' => fn () => $service->create($tom, $this->slot('2026-11-30 17:00'), $c, $lea, ' ', []),
        ];
        foreach ($refused as $name => $attempt) {
            try {
                $attempt();
                self::fail("Expected a refusal: $name");
            } catch (TutoringException) {
                $this->addToAssertionCount(1);
            }
        }

        // A message alone is still enough (the notion may be missing from the list).
        self::assertNotNull($service->create($tom, $this->slot('2026-12-01 17:00'), $c, $lea, 'Les macros du préprocesseur')->getId());
        self::assertNotNull($service->create($tom, $this->slot('2026-12-02 17:00'), $c, $lea, '', array_slice($six, 0, 5))->getId());
    }

    public function testMergingAndRemovingNotionsKeepsTheRequestsConsistent(): void
    {
        $c = $this->subject('Langage C');
        $lea = $this->user('lea.martin', teaches: [$c]);
        $tom = $this->user('tom.bernard');
        $ines = $this->user('ines.garnier');
        $catalog = $this->service(NotionCatalog::class);
        $service = $this->service(RequestService::class);
        $pointers = $this->notion($c, 'Pointeurs');
        $addresses = $this->notion($c, 'Adresses mémoire');
        $files = $this->notion($c, 'Fichiers');

        $slot = $this->slot('2026-11-25 17:00');
        $onlyDuplicate = $service->create($tom, $slot, $c, $lea, '', [$addresses]);
        $both = $service->create($ines, $slot, $c, $lea, '', [$addresses, $pointers]);
        $service->create($tom, $this->slot('2026-11-26 17:00'), $c, $lea, '', [$files]);

        $catalog->merge($lea, $addresses, $pointers);
        self::assertFalse($catalog->remove($lea, $files), 'a notion asked in a request is archived, not deleted');

        $this->em->clear();
        foreach ([$onlyDuplicate, $both] as $request) {
            $names = array_map(static fn ($n) => $n->getName(), $this->em->find(TutoringRequest::class, $request->getId())->getNotions()->toArray());
            self::assertSame(['Pointeurs'], $names);
        }
    }
}
