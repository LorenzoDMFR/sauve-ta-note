<?php

namespace App\Tests\Functional;

use App\Entity\AdminLog;
use App\Entity\SchoolClass;
use App\Entity\TutoringSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** The admin history: what admins change is written down, and each admin sees their classes only. */
final class AdminHistoryTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SchoolClass $fisa3c;
    private SchoolClass $fisa3a;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::mockTime('2026-11-24 10:00:00 UTC');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->persist($this->fisa3c = new SchoolClass('FISA3C', '2026-2027'));
        $this->em->persist($this->fisa3a = new SchoolClass('FISA3A', '2026-2027'));
        $this->em->flush();
    }

    public function testChangesInTheAdminScreensAreWrittenDown(): void
    {
        $nina = $this->user('nina.prigent', $this->fisa3c, [$this->fisa3c]);
        $tom = $this->user('tom.bernard', $this->fisa3c);
        $this->client->loginUser($nina);

        // Nina suspends Tom.
        $crawler = $this->client->request('GET', '/admin/user/'.$tom->getId().'/edit');
        $form = $crawler->selectButton('Sauvegarder les modifications')->form();
        $form['User[isActive]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $log = $this->em->getRepository(AdminLog::class)->findOneBy(['action' => 'user.updated']);
        self::assertNotNull($log);
        self::assertSame('Compte de Tom Bernard modifié : actif', $log->getSummary());
        self::assertSame(['actif' => ['before' => true, 'after' => false]], $log->getDetails());
        self::assertSame($nina->getId(), $log->getActor()?->getId());
        self::assertSame($this->fisa3c->getId(), $log->getSchoolClass()?->getId());

        // A slot created then deleted from the planning.
        $crawler = $this->client->request('GET', '/planning?week=2026-11-23&admin=1');
        $this->client->submit($crawler->selectButton('Créer le créneau')->form(['start' => '2026-11-26T17:00', 'end' => '2026-11-26T18:00', 'room' => 'Moho 1.2']));
        $slot = $this->em->getRepository(TutoringSlot::class)->findOneBy([]);
        $crawler = $this->client->request('GET', '/slots/'.$slot->getId());
        $this->client->submit($crawler->selectButton('Supprimer le créneau')->form());
        $summaries = array_map(static fn (AdminLog $l): string => $l->getSummary(), $this->em->getRepository(AdminLog::class)->findBy(['schoolClass' => $this->fisa3c], ['id' => 'ASC']));
        self::assertContains('Créneau du jeu. 26 nov. 17h00–18h00, Moho 1.2', $summaries);
        self::assertContains('Créneau du jeu. 26 nov. 17h00–18h00 supprimé, 0 demande annulée', $summaries);
    }

    public function testEachAdminSeesTheHistoryOfTheirClasses(): void
    {
        $nina = $this->user('nina.prigent', $this->fisa3c, [$this->fisa3c]);
        $lea = $this->user('lea.martin', $this->fisa3c);
        $lea->setIsAdmin(true);
        $this->em->persist(new AdminLog($nina, 'planning.synced', 'Ligne de FISA3C', $this->fisa3c));
        $this->em->persist(new AdminLog($lea, 'planning.synced', 'Ligne de FISA3A', $this->fisa3a));
        $this->em->persist(new AdminLog($lea, 'class.created', 'Classe FISA3A 2026-2027 créée'));
        $this->em->flush();

        $this->client->loginUser($nina);
        $this->client->request('GET', '/admin/admin-log');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ligne de FISA3C');
        self::assertSelectorTextNotContains('body', 'Ligne de FISA3A');
        self::assertSelectorTextNotContains('body', 'Classe FISA3A 2026-2027 créée');

        $this->client->loginUser($lea);
        $this->client->request('GET', '/admin/admin-log');
        self::assertSelectorTextContains('body', 'Ligne de FISA3A');
        self::assertSelectorTextContains('body', 'Classe FISA3A 2026-2027 créée');
    }

    public function testTheFeedAddressNeverGoesIntoTheHistory(): void
    {
        $lea = $this->user('lea.martin', $this->fisa3c);
        $lea->setIsAdmin(true);
        $this->em->flush();
        $this->client->loginUser($lea);

        $crawler = $this->client->request('GET', '/admin/school-class/'.$this->fisa3a->getId().'/edit');
        $this->client->submit($crawler->selectButton('Sauvegarder les modifications')->form(['SchoolClass[planningIcsUrl]' => 'https://web.isen-ouest.fr/ICS/secret-123.ics']));
        self::assertResponseRedirects();

        $log = $this->em->getRepository(AdminLog::class)->findOneBy(['action' => 'class.updated']);
        self::assertNotNull($log);
        self::assertStringNotContainsString('secret-123', json_encode($log->getDetails(), JSON_THROW_ON_ERROR));
        self::assertSame(['before' => null, 'after' => 'nouvelle adresse secrète'], $log->getDetails()['flux ICS']);
    }

    public function testClassAdminsDownloadTheReviewsOfTheirClasses(): void
    {
        $nina = $this->user('nina.prigent', $this->fisa3c, [$this->fisa3c]);
        $this->client->loginUser($nina);

        $this->client->request('GET', '/admin/reviews');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'FISA3C 2026-2027');
        self::assertSelectorTextNotContains('body', 'FISA3A 2026-2027');

        $this->client->request('GET', '/admin/reviews/'.$this->fisa3c->getId().'/s1');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('bilan-tutorat-FISA3C-2026-2027-S1.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertNotNull($this->em->getRepository(AdminLog::class)->findOneBy(['action' => 'export.review']));

        $this->client->request('GET', '/admin/reviews/'.$this->fisa3a->getId().'/s1');
        self::assertResponseStatusCodeSame(404, 'not her class');
    }

    /** @param list<SchoolClass> $adminOf */
    private function user(string $local, SchoolClass $class, array $adminOf = []): User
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
