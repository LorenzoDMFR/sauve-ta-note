<?php

namespace App\Tests\Functional;

use App\Entity\Notion;
use App\Entity\SchoolClass;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Tutoring\RequestService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Booking a tutor with notions, up to the report that starts from them. */
final class BookingFlowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SchoolClass $schoolClass;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::mockTime('2026-11-24 10:00:00 UTC');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->persist($this->schoolClass = new SchoolClass('FISA3C', '2026-2027'));
    }

    public function testTheTuteePicksNotionsAndTheReportStartsFromThem(): void
    {
        $this->em->persist($c = new Subject('Langage C', $this->schoolClass));
        $lea = $this->makeUser('lea.martin', teaches: [$c]);
        $tom = $this->makeUser('tom.bernard');
        $this->em->persist($pointers = new Notion($c, 'Pointeurs'));
        $this->em->persist($lists = new Notion($c, 'Listes chaînées'));
        $this->em->persist(new Notion($c, 'Fichiers'));
        $start = new \DateTimeImmutable('2026-11-25 16:00 UTC');
        $this->em->persist($slot = new TutoringSlot($this->schoolClass, $start, $start->modify('+1 hour'), 'Moho 1.2'));
        $this->em->flush();

        $this->client->loginUser($tom);
        $crawler = $this->client->request('GET', sprintf('/slots/%d?subject=%d', $slot->getId(), $c->getId()));
        self::assertSelectorTextContains('#booking-notions', 'Ce que tu veux travailler');
        self::assertCount(3, $crawler->filter('input[name="notions[]"]'));

        // Nothing checked and no message: refused, and what was chosen is kept.
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/slots/%d/request', $slot->getId()), [
            'subject' => $c->getId(), 'tutor' => $lea->getId(), 'message' => '', '_csrf_token' => $token,
        ]);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'Coche au moins une notion');

        $this->client->request('POST', sprintf('/slots/%d/request', $slot->getId()), [
            'subject' => $c->getId(), 'tutor' => $lea->getId(), 'message' => '',
            'notions' => [$pointers->getId(), $lists->getId()], '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects('/requests?tab=sent');

        // The tutor sees what to prepare.
        $this->client->loginUser($lea);
        $this->client->request('GET', '/requests');
        self::assertSelectorTextContains('.asked', 'Listes chaînées');
        $request = $this->em->getRepository(TutoringRequest::class)->findOneBy(['tutee' => $tom]);
        self::getContainer()->get(RequestService::class)->accept($request, $request->getTutor());

        // After the session, the report starts with the asked notions checked.
        self::mockTime('2026-11-25 17:30:00 UTC');
        $crawler = $this->client->request('GET', sprintf('/reports/%d/fill', $request->getId()));
        $checked = $crawler->filter('input[name="notions[]"]:checked')->each(static fn ($input) => (int) $input->attr('value'));
        sort($checked);
        $expected = [$pointers->getId(), $lists->getId()];
        sort($expected);
        self::assertSame($expected, $checked);
        self::assertSelectorTextContains('.asked-hint', 'Elles sont pré-cochées');
    }

    public function testWithoutAListTheMessageIsRequired(): void
    {
        $this->em->persist($fhs = new Subject('FHS', $this->schoolClass));
        $this->makeUser('nina.prigent', teaches: [$fhs]);
        $tom = $this->makeUser('tom.bernard');
        $start = new \DateTimeImmutable('2026-11-25 16:00 UTC');
        $this->em->persist($slot = new TutoringSlot($this->schoolClass, $start, $start->modify('+1 hour'), 'Moho 1.2'));
        $this->em->flush();

        $this->client->loginUser($tom);
        $crawler = $this->client->request('GET', sprintf('/slots/%d?subject=%d', $slot->getId(), $fhs->getId()));
        self::assertSelectorTextContains('.booking-form .card', 'pas encore rempli leur liste');
        self::assertNotNull($crawler->filter('#message')->attr('required'));
    }

    private function makeUser(string $local, bool $admin = false, array $teaches = []): User
    {
        $user = (new User($local.'@isen-ouest.yncrea.fr'))->setIsAdmin($admin)->setOnboarded(true)->moveToClass($this->managedClass());
        foreach ($teaches as $subject) {
            $user->addTutorSubject($subject);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** Doctrine is reset after each request: work on a managed copy of the class. */
    private function managedClass(): SchoolClass
    {
        if (null === $this->schoolClass->getId()) {
            return $this->schoolClass;
        }

        return $this->em->find(SchoolClass::class, $this->schoolClass->getId()) ?? $this->schoolClass;
    }
}
