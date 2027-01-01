<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

/**
 * Said for any address, with or without an account.
 */
final class SignInPausedException extends \RuntimeException
{
    /**
     * @param bool $justStarted the caller must record it, after the refused request is rolled back
     */
    public function __construct(public readonly int $retryAfter, public readonly bool $justStarted = false)
    {
        parent::__construct('Too many failed sign-ins. Wait, or choose a new password with "forgotten password".');
    }
}
