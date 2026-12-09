<?php

namespace App\Tests\Functional;

use App\Entity\AllowedEmail;
use App\Entity\SchoolClass;
use App\Entity\Subject;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Enum\RequestStatus;
use App\Repository\TutoringRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Real HTTP flows through the whole app (controllers, security, templates). */
final class AppFlowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SchoolClass $schoolClass;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Keep one kernel (and one Doctrine connection) for the whole test, inside the rollback transaction.
        $this->client->disableReboot();
        self::mockTime('2026-11-24 10:00:00 UTC');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->persist($this->schoolClass = new SchoolClass('FISA3C', '2026-2027'));
        $this->em->flush();
    }

    public function testAnonymousVisitorsAreSentToTheLoginPage(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Les créneaux de tutorat');

        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/login');

        foreach (['/terms' => 'Conditions', '/privacy' => 'Confidentialité', '/legal' => 'Mentions légales'] as $url => $title) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $title);
            self::assertSelectorTextContains('main', 'Lorenzo DE MACEDO');
        }
    }

    public function testTheSiteCanBeInstalledOnAPhone(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
        self::assertSelectorExists('link[rel="apple-touch-icon"]');

        $public = dirname(__DIR__, 2).'/public';
        $manifest = json_decode((string) file_get_contents($public.'/manifest.webmanifest'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('/dashboard', $manifest['start_url']);
        foreach ($manifest['icons'] as $icon) {
            self::assertFileExists($public.$icon['src']);
        }
        self::assertContains('maskable', array_column($manifest['icons'], 'purpose'));
        self::assertFileExists($public.'/sw.js');
        self::assertFileExists($public.'/offline.html');
    }

    public function testPagesAreNotStoredByTheBrowser(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'max-age=0, must-revalidate, no-store, private');
    }

    public function testFirstLoginCreatesTheAccountThenOnboarding(): void
    {
        $this->em->persist(new AllowedEmail('nouveau.venu@isen-ouest.yncrea.fr', $this->schoolClass));
        $this->em->flush();

        $this->client->request('GET', '/login');
        $this->client->submitForm('Recevoir mon code', ['email' => 'Nouveau.Venu@isen-ouest.yncrea.fr']);
        self::assertResponseRedirects('/login/code');
        self::assertEmailCount(1);
        preg_match('/(\d{6})/', (string) self::getMailerMessage()->getSubject(), $m);

        $this->client->followRedirect();
        $this->client->submitForm('Se connecter', ['code' => $m[1]]);
        self::assertResponseRedirects('/welcome');

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'nouveau.venu@isen-ouest.yncrea.fr']);
        self::assertNotNull($user, 'account created after the right code');
        self::assertSame('Nouveau', $user->getFirstName());
        self::assertSame($this->schoolClass->getId(), $user->getSchoolClass()?->getId(), 'the class list decides the class');

        // Until onboarding is done, every page sends back to it.
        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/welcome');
        $this->client->request('GET', '/welcome');
        $this->client->submitForm('C’est parti', ['firstName' => 'Nouveau', 'lastName' => 'Venu']);
        self::assertResponseRedirects('/planning');
    }

    public function testAWrongCodeDoesNotCreateAnAccount(): void
    {
        $this->em->persist(new AllowedEmail('nouveau.venu@isen-ouest.yncrea.fr', $this->schoolClass));
        $this->em->flush();

        $this->client->request('GET', '/login');
        $this->client->submitForm('Recevoir mon code', ['email' => 'nouveau.venu@isen-ouest.yncrea.fr']);
        $this->client->followRedirect();
        $this->client->submitForm('Se connecter', ['code' => '12345']);
        self::assertResponseRedirects('/login/code');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'nouveau.venu@isen-ouest.yncrea.fr']));
    }

    public function testOtherDomainsAreRefused(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Recevoir mon code', ['email' => 'quelquun@gmail.com']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash--error', 'adresse de l’école');
        self::assertEmailCount(0);
    }

    public function testSuspendingAnAccountEndsItsOpenSession(): void
    {
        $tom = $this->makeUser('tom.bernard');
        $this->client->loginUser($tom);
        $this->client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();

        $tom->setIsActive(false);
        $this->em->flush();
        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login');
    }

    public function testACodeWithoutPendingLoginGoesBackToTheEmailStep(): void
    {
        $this->client->request('POST', '/login/code', ['code' => '123456']);
        self::assertResponseRedirects('/login');
    }

    public function testAdminPagesAreReservedToAdmins(): void
    {
        $this->client->loginUser($this->makeUser('tom.bernard'));
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin-slots/new');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/stats');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->makeUser('lea.martin', admin: true));
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/stats?period=all');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#st-demand', 'Demandes par matière');
    }

    public function testAdminCreatesASlotThenAStudentBooksAndTheTutorAccepts(): void
    {
        $c = new Subject('Langage C', $this->schoolClass);
        $this->em->persist($c);
        $admin = $this->makeUser('lea.martin', admin: true, teaches: [$c], seats: 2);
        $tutee = $this->makeUser('tom.bernard');

        // 1. The admin creates a slot from the planning (admin mode).
        $this->client->loginUser($admin);
        $this->client->request('GET', '/planning?week=2026-11-23&admin=1');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Créer le créneau', ['start' => '2026-11-26T17:00', 'end' => '2026-11-26T18:00', 'room' => 'Moho 1.2']);
        self::assertResponseRedirects();
        $slot = $this->em->getRepository(TutoringSlot::class)->findOneBy([]);
        self::assertNotNull($slot);
        self::assertSame('2026-11-26 16:00', $slot->getStartAt()->format('Y-m-d H:i'), 'Paris 17:00 = UTC 16:00');

        // 2. A student opens the slot, picks the subject and sends a request.
        $this->client->loginUser($tutee);
        $this->client->request('GET', '/slots/'.$slot->getId().'?subject='.$c->getId());
        self::assertSelectorTextContains('.tutor-option', 'Lea Martin');
        $this->client->submitForm('Envoyer la demande', ['message' => 'Je bloque sur les pointeurs.']);
        self::assertResponseRedirects('/requests?tab=sent');
        self::assertEmailCount(1);

        // 3. The tutor accepts.
        $requestId = self::getContainer()->get(TutoringRequestRepository::class)->findOneBy([])->getId();
        $this->client->loginUser($admin);
        $this->client->request('GET', '/requests');
        $this->client->submitForm('Accepter', ['place' => 'Foyer']);
        self::assertResponseRedirects('/requests?tab=received');
        // Doctrine is reset after each request: read the row again.
        $request = self::getContainer()->get(TutoringRequestRepository::class)->find($requestId);
        self::assertSame(RequestStatus::Accepted, $request->getStatus());
        self::assertSame('Foyer', $request->getPlace());
    }

    public function testNobodyCanAnswerSomeoneElsesRequest(): void
    {
        $c = new Subject('Langage C', $this->schoolClass);
        $this->em->persist($c);
        $tutor = $this->makeUser('lea.martin', teaches: [$c]);
        $tutee = $this->makeUser('tom.bernard');
        $intruder = $this->makeUser('paul.guerin');
        $slot = new TutoringSlot($this->schoolClass, new \DateTimeImmutable('2026-11-26 16:00 UTC'), new \DateTimeImmutable('2026-11-26 17:00 UTC'));
        $this->em->persist($slot);
        $request = new \App\Entity\TutoringRequest($slot, $c, $tutee, $tutor, 'Aide');
        $this->em->persist($request);
        $this->em->flush();

        $this->client->loginUser($intruder);
        $this->client->request('POST', '/requests/'.$request->getId().'/accept');
        self::assertResponseStatusCodeSame(404);
    }

    private function makeUser(string $local, bool $admin = false, array $teaches = [], int $seats = 1): User
    {
        $user = (new User($local.'@isen-ouest.yncrea.fr'))->setIsAdmin($admin)->setOnboarded(true)->setSeatsPerSlot($seats)->moveToClass($this->managedClass());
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
