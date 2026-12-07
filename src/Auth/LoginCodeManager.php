<?php

namespace App\Auth;

use App\Entity\LoginCode;
use App\Mail\AppMailer;
use App\Repository\LoginCodeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Passwordless login: a 6-digit code is emailed, valid 10 minutes, 5 tries,
 * single use. Only an HMAC of the code is stored.
 *
 * Asking for a new code does not cancel the previous ones (the last 3 stay
 * valid), so a stranger who types your address cannot break the code you
 * just received.
 */
final class LoginCodeManager
{
    public const VALIDITY_MINUTES = 10;
    public const KEPT_CODES = 3;

    public function __construct(
        private readonly EmailPolicy $policy,
        private readonly LoginCodeRepository $codes,
        private readonly EntityManagerInterface $em,
        private readonly AppMailer $mailer,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Target('login_code_ip')] private readonly RateLimiterFactoryInterface $ipLimiter,
        #[Target('login_code_email_ip')] private readonly RateLimiterFactoryInterface $emailIpLimiter,
        #[Target('login_code_email')] private readonly RateLimiterFactoryInterface $emailLimiter,
        #[Target('login_code_global')] private readonly RateLimiterFactoryInterface $globalLimiter,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    /**
     * Sends a code when the address is allowed. The caller always shows the
     * same neutral message, so nobody can test which addresses exist.
     *
     * @throws TooManyCodeRequestsException
     */
    public function requestCode(string $email, string $ip): void
    {
        $email = EmailPolicy::normalize($email);

        // Generous per-IP limit: a whole class may share the school's IP address.
        $this->consume($this->ipLimiter->create($ip));

        if (!$this->policy->isAllowed($email)) {
            $this->logger->info('Login code refused for {email}', ['email' => $email]);

            return;
        }

        $emailIpLimiter = $this->emailIpLimiter->create(hash('sha256', $email.'|'.$ip));
        $emailLimiter = $this->emailLimiter->create($email);
        $this->consume($emailIpLimiter);
        $this->consume($emailLimiter);
        // Daily cap below the mail provider quota: an attack cannot burn it for everybody.
        $this->consume($this->globalLimiter->create('all'));

        $now = $this->clock->now();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $loginCode = new LoginCode($email, $this->hash($email, $code), $now->modify(sprintf('+%d minutes', self::VALIDITY_MINUTES)));
        $this->em->persist($loginCode);
        $this->em->flush();

        try {
            $this->mailer->loginCode($email, $code);
        } catch (TransportExceptionInterface $e) {
            // The code never left the server: burn it and do not count it against the student.
            $loginCode->markUsed($now);
            $this->em->flush();
            $emailIpLimiter->reset();
            $emailLimiter->reset();
            throw $e;
        }
    }

    /**
     * Server-side rescue (console only, needs SSH access): creates a valid code
     * without sending any email, for when the school mail filter blocks the codes.
     */
    public function issueWithoutEmail(string $email): ?string
    {
        $email = EmailPolicy::normalize($email);
        if (!$this->policy->isAllowed($email)) {
            return null;
        }
        $now = $this->clock->now();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->em->persist(new LoginCode($email, $this->hash($email, $code), $now->modify(sprintf('+%d minutes', self::VALIDITY_MINUTES))));
        $this->em->flush();

        return $code;
    }

    public function verify(string $email, string $code): bool
    {
        $email = EmailPolicy::normalize($email);
        $code = preg_replace('/\D/', '', $code) ?? '';
        $now = $this->clock->now();

        $candidates = $this->codes->findUsable($email, $now, self::KEPT_CODES);
        if ([] === $candidates) {
            return false;
        }

        $hash = 6 === strlen($code) ? $this->hash($email, $code) : '';
        foreach ($candidates as $candidate) {
            if ('' !== $hash && hash_equals($candidate->getCodeHash(), $hash)) {
                // Success: this code and all the other pending ones are burnt.
                $candidate->markUsed($now);
                $this->codes->invalidateFor($email, $now);
                $this->em->flush();

                return true;
            }
        }

        // Wrong code: every pending code of this address loses one try (5 tries in total).
        foreach ($candidates as $candidate) {
            $candidate->registerAttempt();
        }
        $this->em->flush();

        return false;
    }

    private function consume(\Symfony\Component\RateLimiter\LimiterInterface $limiter): void
    {
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyCodeRequestsException($limit->getRetryAfter());
        }
    }

    private function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', $email.'|'.$code, $this->secret);
    }
}
