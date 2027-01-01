<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

/**
 * The session must be ended, after the refused request is rolled back.
 */
final class SessionTokenReusedException extends \RuntimeException
{
    public function __construct(public readonly string $sessionId, public readonly string $userId)
    {
        parent::__construct('This refresh token was already used.');
    }
}
