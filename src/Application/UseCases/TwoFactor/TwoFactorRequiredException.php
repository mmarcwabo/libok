<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

/**
 * The password was right. The challenge goes back with the code.
 */
final class TwoFactorRequiredException extends \RuntimeException
{
    public function __construct(#[\SensitiveParameter] public readonly string $challenge)
    {
        parent::__construct('Enter the code of your authenticator app.');
    }
}
