<?php

namespace App\Auth;

final class TooManyCodeRequestsException extends \RuntimeException
{
    public function __construct(public readonly \DateTimeImmutable $retryAfter)
    {
        parent::__construct('Too many login codes requested.');
    }
}
