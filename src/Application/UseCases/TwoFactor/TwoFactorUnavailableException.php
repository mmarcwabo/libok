<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

/**
 * APP_ENCRYPTION_KEY is missing or wrong. Recovery codes still work.
 */
final class TwoFactorUnavailableException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Authenticator codes cannot be checked at the moment. A recovery code still works.', 0, $previous);
    }
}
