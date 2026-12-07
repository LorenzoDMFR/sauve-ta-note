<?php

namespace App\Tests\Functional;

use App\Entity\AllowedEmail;
use App\Entity\SchoolClass;
use App\Entity\Subject;
use App\Entity\TutoringSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestBrowserToken;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Classes are separate worlds; class admins only manage theirs. */
final class ClassesFlowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SchoolClass $fisa3c;
    private SchoolClass $fisa3a;
    private TutoringSlot $slotInA;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::mockTime('2026-11-24 10:00:00 UTC');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->persist($this->fisa3c = new SchoolClass('FISA3C', '2026-2027'));
        $this->em->persist($this->fisa3a = new SchoolClass('FISA3A', '2026-2027'));
        $this->em->persist(new Subject('Langage C', $this->fisa3c));
        $this->em->persist(new Subject('Langage C', $this->fisa3a));
        $start = new \DateTimeImmutable('2026-11-26 16:00 UTC');
        $this->em->persist($this->slotInA = new TutoringSlot($this->fisa3a, $start, $start->modify('+1 hour'), 'Moho 2.1'));
        $this->em->flush();
    }

    public function testAStudentOnlySeesTheirClass(): void
    {
        $tom = $this->user('tom.bernard', $this->fisa3c);
        $this->client->loginUser($tom);

        $this->client->request('GET', '/planning');
        self::assertSelectorTextContains('h1', 'Planning FISA3C');
        self::assertSelectorTextContains('.class-chip', 'FISA3C');
        self::assertSelectorNotExists('#class-switch', 'a student cannot switch class');

        $this->client->request('GET', '/slots/'.$this->slotInA->getId());
        self::assertResponseStatusCodeSame(404, 'a slot of another class does not exist for them');

        // Even by hand, a student cannot pick another class.
        $this->client->request('GET', '/dashboard');
        $this->client->request('POST', '/class/select', ['class' => $this->fisa3a->getId(), '_csrf_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAStudentInNoClassListIsToldSo(): void
    {
        $this->client->loginUser($this->user('perdu.quelquepart', null));
        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/no-class');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'aucune classe');
    }

    public function testAClassAdminOnlyManagesTheirClass(): void
    {
        $nina = $this->user('nina.prigent', $this->fisa3c, adminOf: [$this->fisa3c]);
        $emma = $this->user('emma.leroy', $this->fisa3a);
        $this->user('tom.bernard', $this->fisa3c);
        $this->client->loginUser($nina);

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'FISA3C 2026-2027 · les 30 derniers jours');

        // Admin screens list the elements of FISA3C only.
        $this->client->request('GET', '/admin/user');
        self::assertSelectorTextContains('body', 'Tom');
        self::assertSelectorTextNotContains('body', 'Emma');
        $this->client->request('GET', '/admin/user/'.$emma->getId().'/edit');
        self::assertResponseStatusCodeSame(403, 'a student of another class cannot be edited');

        // Follow-up of another class's student: unknown.
        $this->client->request('GET', '/admin/follow-up/person/'.$emma->getId());
        self::assertResponseStatusCodeSame(404);

        // Classes are managed by school admins only.
        $this->client->request('GET', '/admin/school-class');
        self::assertResponseStatusCodeSame(403);

        // Planning admin mode: the slot of FISA3A is not hers to delete.
        $crawler = $this->client->request('GET', '/planning?admin=1');
        $token = $crawler->filter('#slot-form input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/admin-slots/'.$this->slotInA->getId().'/cancel', ['_csrf_token' => $token]);
        $this->em->clear();
        self::assertFalse($this->em->find(TutoringSlot::class, $this->slotInA->getId())->isCancelled());
    }

    public function testASchoolAdminSwitchesClassAndMovesStudentsAtTheStartOfTheYear(): void
    {
        $lastYear = (new SchoolClass('FISA2C', '2025-2026'))->setIsArchived(true);
        $this->em->persist($lastYear);
        $this->em->persist(new AllowedEmail('jules.marchand@isen-ouest.yncrea.fr', $lastYear));
        $jules = $this->user('jules.marchand', $lastYear);
        $lea = $this->user('lea.martin', $this->fisa3c);
        $lea->setIsAdmin(true);
        $this->em->flush();
        $this->client->loginUser($lea);

        // School admin pages: the classes, and an overview of every class.
        $this->client->request('GET', '/admin/school-class');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'FISA3A');
        $this->client->request('GET', '/admin?class=all');
        self::assertSelectorTextContains('body', 'Toutes les classes · les 30 derniers jours');
        self::assertSelectorTextContains('body', 'Les classes');
        $this->client->request('GET', '/admin/follow-up?class='.$this->fisa3a->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/stats');
        self::assertResponseIsSuccessful();

        // The class menu of the top bar.
        $crawler = $this->client->request('GET', '/planning');
        self::assertSelectorExists('#class-switch');
        $token = $crawler->filter('.class-switch input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/class/select', ['class' => $this->fisa3a->getId(), 'back' => '/planning', '_csrf_token' => $token]);
        self::assertResponseRedirects('/planning');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Planning FISA3A');

        // New school year: importing the FISA3A list moves Jules (from last year's archived class) and his account.
        $crawler = $this->client->request('GET', '/admin-tools/emails');
        $form = $crawler->selectButton('Ajouter à la liste')->form(['class' => (string) $this->fisa3a->getId(), 'emails' => "jules.marchand@isen-ouest.yncrea.fr\nnouvelle.recrue@isen-ouest.yncrea.fr"]);
        $this->client->submit($form);
        self::assertSelectorTextContains('.report', '1 ajoutée(s), 1 déplacée(s)');
        $this->em->clear();
        self::assertSame($this->fisa3a->getId(), $this->em->find(User::class, $jules->getId())->getSchoolClass()->getId());
    }

    public function testAdminSessionsOpenedBeforeTheClassesStillWork(): void
    {
        $lorenzo = $this->user('lorenzo.de-macedo', $this->fisa3c);
        $lorenzo->setIsAdmin(true);
        $this->em->flush();
        // A session opened before the update: its token only knows ROLE_USER and ROLE_ADMIN.
        $this->client->request('GET', '/login');
        $token = new TestBrowserToken(['ROLE_USER', 'ROLE_ADMIN'], $lorenzo, 'main');
        $session = $this->client->getRequest()->getSession();
        $session->set('_security_main', serialize($token));
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/planning?week=2026-11-23&admin=1');
        $this->client->submit($crawler->selectButton('Créer le créneau')->form(['start' => '2026-11-27T17:00', 'end' => '2026-11-27T18:00']));
        self::assertResponseRedirects('/planning?week=2026-11-23&admin=1');
        self::assertNotNull($this->em->getRepository(TutoringSlot::class)->findOneBy(['schoolClass' => $this->fisa3c]));
    }

    /** @param list<SchoolClass> $adminOf */
    private function user(string $local, ?SchoolClass $class, array $adminOf = []): User
    {
        $user = (new User($local.'@isen-ouest.yncrea.fr'))->setOnboarded(true)->moveToClass($class);
        foreach ($adminOf as $administered) {
            $user->addAdministeredClass($administered);
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
