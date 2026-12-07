<?php

namespace App\Tests\Integration;

use App\Auth\LoginCodeManager;
use App\Entity\LoginCode;

final class LoginCodeManagerTest extends IntegrationTestCase
{
    private function lastCode(): string
    {
        preg_match('/(\d{6})/', (string) self::getMailerMessage()?->getSubject(), $m);

        return $m[1];
    }

    public function testOnlyAllowedSchoolAddressesReceiveACode(): void
    {
        $manager = $this->service(LoginCodeManager::class);
        $this->user('lea.martin');

        $manager->requestCode('someone@gmail.com', '1.2.3.4');
        $manager->requestCode('stranger@isen-ouest.yncrea.fr', '1.2.3.4'); // not in the class list
        self::assertEmailCount(0);

        $manager->requestCode('Lea.Martin@isen-ouest.yncrea.fr', '1.2.3.4');
        self::assertEmailCount(1);
    }

    public function testACodeWorksOnceAndOnlyBeforeItExpires(): void
    {
        $manager = $this->service(LoginCodeManager::class);
        $this->user('lea.martin');
        $email = 'lea.martin@isen-ouest.yncrea.fr';

        $manager->requestCode($email, '1.2.3.4');
        $code = $this->lastCode();
        self::assertTrue($manager->verify($email, substr($code, 0, 3).' '.substr($code, 3)), 'spaces are ignored');
        self::assertFalse($manager->verify($email, $code), 'single use');

        $manager->requestCode($email, '1.2.3.4');
        $code = $this->lastCode();
        self::mockTime('2026-11-24 10:11:00 UTC'); // 11 minutes later
        self::assertFalse($manager->verify($email, $code), 'expired after 10 minutes');
    }

    public function testANewCodeDoesNotBreakThePreviousOne(): void
    {
        $manager = $this->service(LoginCodeManager::class);
        $this->user('lea.martin');
        $email = 'lea.martin@isen-ouest.yncrea.fr';

        $manager->requestCode($email, '1.2.3.4');
        $first = $this->lastCode();
        $manager->requestCode($email, '5.6.7.8'); // someone else types the same address
        self::assertTrue($manager->verify($email, $first), 'the code already received still works');
        self::assertFalse($manager->verify($email, $this->lastCode()), 'after a success, every pending code is burnt');
    }

    public function testFiveWrongTriesBurnTheCode(): void
    {
        $manager = $this->service(LoginCodeManager::class);
        $this->user('lea.martin');
        $email = 'lea.martin@isen-ouest.yncrea.fr';
        $manager->requestCode($email, '1.2.3.4');
        $code = $this->lastCode();
        $wrong = '000000' === $code ? '111111' : '000000';

        for ($i = 0; $i < LoginCode::MAX_ATTEMPTS; ++$i) {
            self::assertFalse($manager->verify($email, $wrong));
        }
        self::assertFalse($manager->verify($email, $code), 'even the right code is refused after 5 tries');
    }

    public function testAFailedEmailDoesNotCountAgainstTheStudent(): void
    {
        $this->user('lea.martin');
        $email = 'lea.martin@isen-ouest.yncrea.fr';
        $failing = new class implements \Symfony\Component\Mailer\MailerInterface {
            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new \Symfony\Component\Mailer\Exception\TransportException('535 Incorrect authentication data');
            }
        };
        $mailer = new \App\Mail\AppMailer($failing, $this->service(\App\Repository\UserRepository::class), $this->service(\App\Repository\TutoringRequestRepository::class), self::getContainer()->get('logger'), 'Test <test@example.com>');
        $limiters = static fn (string $id, int $limit = 1) => new \Symfony\Component\RateLimiter\RateLimiterFactory(['id' => $id, 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 hour'], new \Symfony\Component\RateLimiter\Storage\InMemoryStorage());
        $manager = new LoginCodeManager(
            $this->service(\App\Auth\EmailPolicy::class), $this->service(\App\Repository\LoginCodeRepository::class), $this->em, $mailer,
            self::getContainer()->get('clock'), self::getContainer()->get('logger'),
            $limiters('ip', 100), $limiters('email_ip'), $limiters('email'), new \Symfony\Component\RateLimiter\RateLimiterFactory(['id' => 'g', 'policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 day'], new \Symfony\Component\RateLimiter\Storage\InMemoryStorage()),
            'secret',
        );

        // With a limit of 1 code per address, two failed sends in a row must still be allowed.
        foreach ([1, 2] as $try) {
            try {
                $manager->requestCode($email, '1.2.3.4');
                self::fail('The transport error must reach the caller.');
            } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->service(\App\Repository\LoginCodeRepository::class)->findUsable($email, new \DateTimeImmutable('2026-11-24 10:00 UTC'), 3), 'unsent codes are burnt');
    }

    public function testTheRescueCodeWorksWithoutEmailAndOnlyForAllowedAddresses(): void
    {
        $manager = $this->service(LoginCodeManager::class);
        $this->user('lea.martin');

        self::assertNull($manager->issueWithoutEmail('stranger@isen-ouest.yncrea.fr'));
        $code = $manager->issueWithoutEmail('lea.martin@isen-ouest.yncrea.fr');
        self::assertEmailCount(0);
        self::assertTrue($manager->verify('lea.martin@isen-ouest.yncrea.fr', (string) $code));
    }

    public function testOnlyTheHashIsStored(): void
    {
        $this->user('lea.martin');
        $this->service(LoginCodeManager::class)->requestCode('lea.martin@isen-ouest.yncrea.fr', '1.2.3.4');
        $stored = $this->em->getRepository(LoginCode::class)->findOneBy([]);

        self::assertNotSame($this->lastCode(), $stored->getCodeHash());
        self::assertSame(64, strlen($stored->getCodeHash()));
    }
}
