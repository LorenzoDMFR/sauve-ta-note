<?php

namespace App\Tests\Functional;

use App\Entity\Notion;
use App\Entity\SchoolClass;
use App\Entity\SessionReport;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Session reports and follow-up through real HTTP requests. */
final class ReportFlowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SchoolClass $schoolClass;
    private Subject $c;
    private User $lea;
    private User $tom;
    private TutoringRequest $session;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::mockTime('2026-11-24 10:00:00 UTC');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->em->persist($this->schoolClass = new SchoolClass('FISA3C', '2026-2027'));
        $this->em->persist($this->c = new Subject('Langage C', $this->schoolClass));
        $this->lea = $this->makeUser('lea.martin', teaches: [$this->c]);
        $this->tom = $this->makeUser('tom.bernard');
        $this->em->persist(new Notion($this->c, 'Pointeurs'));
        $this->em->persist(new Notion($this->c, 'Listes chaînées'));
        $start = new \DateTimeImmutable('2026-11-23 16:00 UTC');
        $this->em->persist($slot = new TutoringSlot($this->schoolClass, $start, $start->modify('+1 hour'), 'Moho 1.2'));
        $this->session = new TutoringRequest($slot, $this->c, $this->tom, $this->lea, 'Pointeurs');
        $this->session->accept($start, null);
        $this->em->persist($this->session);
        $this->em->flush();
    }

    public function testTheTutorFillsTheReportAndTheTuteeReadsIt(): void
    {
        $this->client->loginUser($this->lea);
        $crawler = $this->client->request('GET', '/dashboard');
        self::assertSelectorTextContains('.tabbar .count--warm', '1');
        self::assertSelectorTextContains('main', '1 fiche de séance à remplir');

        $this->client->request('GET', '/reports');
        self::assertSelectorTextContains('.todo-card', 'Tom Bernard');

        // A new notion typed in the form joins the shared list and is checked.
        $crawler = $this->client->request('GET', '/reports/'.$this->session->getId().'/fill');
        $form = $crawler->selectButton('Ajouter')->form(['new_notion' => 'passage par adresse']);
        $crawler = $this->client->submit($form);
        self::assertSelectorTextContains('.flash--success', '« Passage par adresse » est ajoutée');

        // The same notion written differently is not added twice.
        $form = $crawler->selectButton('Ajouter')->form(['new_notion' => 'la liste chainee']);
        $crawler = $this->client->submit($form);
        self::assertSelectorTextContains('.flash--success', '« Listes chaînées » était déjà dans la liste');
        self::assertCount(3, $this->em->getRepository(Notion::class)->findBy(['subject' => $this->c]));

        $form = $crawler->selectButton('Enregistrer la fiche')->form([
            'minutes' => '45',
            'before' => 'Confondait * et &',
            'after' => 'Sait écrire swap',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/reports');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', 'Fiche enregistrée');

        $this->em->clear();
        $report = $this->em->getRepository(SessionReport::class)->findOneBy(['request' => $this->session->getId()]);
        self::assertSame(45, $report->getDurationMinutes());
        self::assertSame(['Listes chaînées', 'Passage par adresse'], array_map(static fn (Notion $n): string => $n->getName(), $report->getNotions()->toArray()));

        // The tutee sees the report, read only.
        $this->client->loginUser($this->tom);
        $this->client->request('GET', '/reports?tab=received');
        self::assertSelectorTextContains('.report-card', 'Fiche remplie');
        $this->client->request('GET', '/reports/'.$this->session->getId());
        self::assertSelectorTextContains('main', 'Sait écrire swap');
        $this->client->request('GET', '/reports/'.$this->session->getId().'/fill');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOthersCannotSeeAReport(): void
    {
        $this->client->loginUser($this->makeUser('ines.garnier'));
        $this->client->request('GET', '/reports/'.$this->session->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/follow-up');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTutorsEditTheNotionListOfTheirSubjects(): void
    {
        $this->client->loginUser($this->lea);
        $crawler = $this->client->request('GET', '/notions');
        self::assertSelectorTextContains('main', '2 notions en Langage C');

        $this->client->submit($crawler->filter('form')->eq(0)->form(['name' => 'Pointeur de fonction']));
        self::assertSelectorTextContains('.similar', 'Une notion proche existe déjà');
        $crawler = $this->client->submitForm('C’est différent : ajouter « Pointeur de fonction »');
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main', '3 notions en Langage C');

        // Merge "Pointeur de fonction" into "Pointeurs".
        $duplicate = $this->em->getRepository(Notion::class)->findOneBy(['name' => 'Pointeur de fonction']);
        $keep = $this->em->getRepository(Notion::class)->findOneBy(['name' => 'Pointeurs']);
        $this->client->request('POST', '/notions/'.$duplicate->getId().'/merge', [
            'into' => $keep->getId(),
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', 'est fusionnée dans « Pointeurs »');

        // Tom teaches nothing: he cannot touch the list.
        $this->client->loginUser($this->tom);
        $this->client->request('POST', '/notions/'.$keep->getId().'/remove');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheTutorDownloadsTheirCertificateAndAnyoneCanCheckIt(): void
    {
        $notion = $this->em->getRepository(Notion::class)->findOneBy(['name' => 'Pointeurs']);
        $report = new SessionReport($this->session, new \DateTimeImmutable());
        $report->fill(false, 60, [$notion], null, null);
        $this->em->persist($report);
        $this->em->flush();

        $this->client->loginUser($this->lea);
        $this->client->request('GET', '/reports?tab=given');
        self::assertSelectorTextContains('.attestation-card', 'Mon attestation de tutorat');
        $this->client->request('GET', '/reports/attestation?period=year');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('attestation-tutorat-Lea-Martin', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        // The verification page is public.
        $code = self::getContainer()->get(\App\Export\AttestationService::class)->build($this->lea, self::getContainer()->get(\App\Stats\FilterFactory::class)->period('year'))['code'];
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/attestation/verify/'.$code);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.verify', 'Attestation authentique');
        self::assertSelectorTextContains('.verify', 'Lea Martin');
        $this->client->request('GET', '/attestation/verify/'.str_replace('.60.', '.90.', $code));
        self::assertSelectorTextContains('.verify', 'Code inconnu');

        // An admin can download it too, and it goes into the history.
        $this->client->loginUser($this->makeUser('admin.prof', admin: true));
        $this->client->request('GET', '/admin/follow-up/person/'.$this->lea->getId().'/attestation?period=all');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertNotNull($this->em->getRepository(\App\Entity\AdminLog::class)->findOneBy(['action' => 'export.attestation']));
    }

    public function testAdminsFollowEveryTutorAndTutee(): void
    {
        $this->client->loginUser($this->makeUser('admin.prof', admin: true));
        foreach (['tutors' => 'Lea Martin', 'tutees' => 'Tom Bernard', 'notions' => 'Aucune fiche ni demande', 'sessions' => 'Manquante'] as $view => $text) {
            $this->client->request('GET', '/admin/follow-up?period=all&view='.$view);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $text);
        }
        $this->client->request('GET', '/admin/follow-up/person/'.$this->lea->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Comme tuteur');
        $this->client->request('GET', '/admin/follow-up/session/'.$this->session->getId());
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/admin/follow-up/export?period=all');
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBFClasse;Date;", $csv);
        self::assertStringContainsString(';"Langage C";"Lea Martin";"Tom Bernard";"Fiche manquante";60;', $csv);
        self::assertStringContainsString('"Notions demandées";"Notions vues"', $csv);
    }

    public function testAdminFiltersAlertsAndPersonExport(): void
    {
        $this->client->loginUser($this->makeUser('admin.prof', admin: true));

        // Dashboard: the last 30 days and what needs attention (Léa has not filled yesterday's report yet).
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'FISA3C 2026-2027 · les 30 derniers jours');
        self::assertSelectorTextContains('#st-alerts-title', 'Rien à signaler');

        // Four days later, the report is late.
        self::mockTime('2026-11-28 10:00:00 UTC');
        $this->client->request('GET', '/admin/follow-up?period=30d');
        self::assertSelectorTextContains('#st-alerts-title', 'À surveiller');
        self::assertSelectorTextContains('.st-alert-list', 'Lea Martin');

        // Only the missing reports, for one subject, over chosen dates.
        $crawler = $this->client->request('GET', sprintf('/admin/follow-up?period=custom&from=2026-11-01&to=2026-11-30&subject=%d&view=sessions&state=missing', $this->c->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.st-filters__period', 'Du 1 nov. 2026 au 30 nov. 2026 · Langage C');
        self::assertCount(1, $crawler->filter('#st-sessions tbody tr:not([data-empty])'));
        self::assertSelectorExists('.st-dates.is-open');

        $this->client->request('GET', '/admin/stats?period=custom&from=2026-11-01&to=2026-11-30');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#st-demand', 'Demandes par matière');
        self::assertSelectorTextContains('#st-notions', 'Notions les plus demandées');

        $this->client->request('GET', sprintf('/admin/follow-up/person/%d?period=all', $this->tom->getId()));
        self::assertSelectorTextContains('body', 'Comme élève');
        self::assertSelectorTextContains('body', 'Ses tuteurs');
        $this->client->request('GET', sprintf('/admin/follow-up/export?period=all&person=%d', $this->tom->getId()));
        self::assertStringContainsString('suivi-tutorat-tom-bernard-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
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
