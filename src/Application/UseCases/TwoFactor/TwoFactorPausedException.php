<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

/**
 * Too many wrong codes for this account.
 */
final class TwoFactorPausedException extends \RuntimeException
{
    public function __construct(public readonly string $userId, public readonly int $retryAfter, public readonly bool $justStarted = false)
    {
        parent::__construct('Too many wrong codes. Please retry later.');
    }
}
