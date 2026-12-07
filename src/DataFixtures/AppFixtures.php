<?php

namespace App\DataFixtures;

use App\Command\SeedSubjectsCommand;
use App\Entity\AllowedEmail;
use App\Entity\Notion;
use App\Entity\SessionReport;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Planning\PlanningSynchronizer;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * Demo data for local development only (./dev reset). Fictitious students.
 * Sign in as lea.martin@isen-ouest.yncrea.fr (admin): the code arrives in Mailpit.
 */
final class AppFixtures extends Fixture
{
    public function __construct(private readonly PlanningSynchronizer $synchronizer)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $subjects = [];
        foreach (SeedSubjectsCommand::DEFAULT_SUBJECTS as $name) {
            $manager->persist($subjects[$name] = new Subject($name));
        }

        $people = [
            ['lea.martin', true, ['Langage C'], 2],
            ['hugo.le-gall', false, ['Probabilités', 'Mathématiques'], 1],
            ['sarah.kerboul', false, ['Physique'], 1],
            ['nina.prigent', false, ['Probabilités', 'Mathématiques'], 2],
            ['yanis.morel', false, ['Langage C'], 1],
            ['paul.guerin', false, ['Anglais'], 3],
            ['tom.bernard', false, [], 1],
            ['ines.garnier', false, [], 1],
        ];
        $users = [];
        foreach ($people as [$local, $admin, $teaches, $seats]) {
            $email = $local.'@isen-ouest.yncrea.fr';
            $manager->persist(new AllowedEmail($email));
            $user = (new User($email))->setIsAdmin($admin)->setOnboarded(true)->setSeatsPerSlot($seats);
            foreach ($teaches as $name) {
                $user->addTutorSubject($subjects[$name]);
            }
            $manager->persist($users[$local] = $user);
        }
        $manager->flush();

        // Tutoring slots on the "Réunion" times of the sample timetable, plus a free evening.
        // If those dates are already past, use the next weekdays at 19:00 instead
        // (after every wanted slot, so a replacement never overlaps one of them).
        $paris = new \DateTimeZone('Europe/Paris');
        $utc = new \DateTimeZone('UTC');
        $wanted = ['2026-11-25 17:00', '2026-11-26 17:00', '2026-12-02 16:45'];
        $slots = [];
        $fallback = new \DateTimeImmutable('tomorrow 19:00', $paris);
        foreach ($wanted as $time) {
            $start = new \DateTimeImmutable($time, $paris);
            while ($start <= new \DateTimeImmutable('now', $paris)) {
                $start = $fallback;
                do {
                    $fallback = $fallback->modify('+1 day');
                } while ((int) $fallback->format('N') > 5);
            }
            $slot = (new TutoringSlot($start->setTimezone($utc), $start->modify('+1 hour')->setTimezone($utc), 'Moho 1.2', $users['lea.martin']))
                ->setFromEvent('2026-11-26 17:00' !== $time);
            $manager->persist($slots[] = $slot);
        }
        $manager->flush();

        // Shared notion lists (FHS has none yet, to show the booking without a list).
        $lists = [
            'Langage C' => ['Pointeurs', 'Allocation dynamique (malloc, free)', 'Listes chaînées', 'Structures', 'Tableaux à deux dimensions', 'Fichiers', 'Passage par adresse', 'Chaînes de caractères'],
            'Probabilités' => ['Loi binomiale', 'Probabilités conditionnelles', 'Variables aléatoires', 'Espérance et variance', 'Loi de Poisson'],
            'Mathématiques' => ['Intégrales', 'Suites numériques', 'Équations différentielles', 'Nombres complexes', 'Développements limités'],
            'Physique' => ['Mécanique du point', 'Électrocinétique', 'Oscillateurs'],
            'Anglais' => ['Oral : se présenter', 'Temps du passé', 'Vocabulaire technique', 'Compréhension écrite'],
        ];
        $notions = [];
        foreach ($lists as $subject => $names) {
            foreach ($names as $k => $name) {
                $creator = $users[['Langage C' => 'lea.martin', 'Probabilités' => 'hugo.le-gall', 'Mathématiques' => 'nina.prigent', 'Physique' => 'sarah.kerboul', 'Anglais' => 'paul.guerin'][$subject]];
                $manager->persist($notions[$subject][$k] = new Notion($subjects[$subject], $name, $creator));
            }
        }
        $manager->flush();

        $c = $notions['Langage C'];
        $manager->persist(new TutoringRequest($slots[0], $subjects['Langage C'], $users['tom.bernard'], $users['lea.martin'], 'Je bloque dès qu’il faut parcourir la liste.', [$c[0], $c[2]]));
        $manager->persist(new TutoringRequest($slots[0], $subjects['Langage C'], $users['ines.garnier'], $users['lea.martin'], '', [$c[1], $c[3]]));
        $accepted = new TutoringRequest($slots[1], $subjects['Physique'], $users['lea.martin'], $users['sarah.kerboul'], 'Les exercices du TD 4.', [$notions['Physique'][0]]);
        $accepted->accept(new \DateTimeImmutable(), null);
        $manager->persist($accepted);
        $manager->flush();

        // Past sessions over the last 6 weeks, so the admin statistics have something to show.
        $history = [
            ['Langage C', 'lea.martin', ['tom.bernard', 'ines.garnier']],
            ['Probabilités', 'hugo.le-gall', ['tom.bernard']],
            ['Langage C', 'yanis.morel', ['paul.guerin']],
            ['Anglais', 'paul.guerin', ['ines.garnier', 'tom.bernard']],
            ['Physique', 'sarah.kerboul', ['lea.martin']],
            ['Mathématiques', 'nina.prigent', ['tom.bernard', 'ines.garnier']],
        ];
        $past = [];
        $monday = new \DateTimeImmutable('monday this week 12:30', $paris);
        foreach (range(6, 1) as $weeksAgo) {
            $start = $monday->modify(sprintf('-%d weeks +2 days', $weeksAgo))->setTimezone($utc);
            $slot = new TutoringSlot($start, $start->modify('+1 hour'), 'Moho 1.2', $users['lea.martin']);
            $manager->persist($slot);
            foreach ($history as $k => [$subject, $tutor, $tutees]) {
                if (($k + $weeksAgo) % 2 !== 0) {
                    continue; // not every pair every week
                }
                foreach ($tutees as $tutee) {
                    if ($tutee === $tutor) {
                        continue;
                    }
                    $list = $notions[$subject];
                    $n = count($past);
                    $picks = array_unique([$n % count($list), (2 * $n) % count($list)]);
                    $asked = 0 === $n % 4 ? [] : array_values(array_map(static fn (int $k): Notion => $list[$k], $picks));
                    $done = new TutoringRequest($slot, $subjects[$subject], $users[$tutee], $users[$tutor], [] === $asked ? 'Révisions avant le partiel' : '', $asked);
                    $done->accept(new \DateTimeImmutable(), null);
                    $done->complete();
                    $manager->persist($done);
                    $past[] = [$done, $weeksAgo];
                }
            }
        }
        $manager->flush();

        // Reports for most past sessions. Léa (2 weeks ago) and Paul (last week)
        // still have reports to fill, so the reminders show up.
        $comments = [
            ['Ne voyait pas comment démarrer les exercices du TD.', 'Exercices refaits seul à la fin. À revoir avant le partiel.'],
            ['Confusions dans le cours, surtout les définitions.', 'Les définitions sont claires. Encore un peu lent sur les calculs.'],
            [null, 'Bonne séance, plus de blocage sur ce chapitre.'],
            ['Avait raté le dernier cours.', null],
        ];
        foreach ($past as $i => [$request, $weeksAgo]) {
            $tutor = $request->getTutor()->getEmail();
            if ((2 === $weeksAgo && str_starts_with($tutor, 'lea.')) || (1 === $weeksAgo && str_starts_with($tutor, 'paul.'))) {
                continue;
            }
            $report = new SessionReport($request, new \DateTimeImmutable());
            $list = $notions[$request->getSubject()->getName()];
            // Usually what was asked, sometimes something else came up during the session.
            $picked = $request->getNotions()->isEmpty() ? [$list[$i % count($list)], $list[($i + 2) % count($list)]] : $request->getNotions()->toArray();
            if (0 === $i % 3 && !in_array($list[($i + 1) % count($list)], $picked, true)) {
                $picked[] = $list[($i + 1) % count($list)];
            }
            [$before, $after] = $comments[$i % count($comments)];
            $absent = 4 === $i;
            $report->fill($absent, 0 === $i % 4 ? 45 : 60, $picked, $absent ? 'Absence sans prévenir.' : $before, $after);
            $manager->persist($report);
        }
        $manager->flush();

        // Import the sample timetable (tests/Fixtures/planning_sample.ics by default).
        $this->synchronizer->sync();
    }
}
