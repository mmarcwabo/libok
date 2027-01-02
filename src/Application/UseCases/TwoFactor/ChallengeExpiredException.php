<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

/**
 * Too late, or something changed since the password was checked.
 */
final class ChallengeExpiredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Sign in again with your password.');
    }
}
