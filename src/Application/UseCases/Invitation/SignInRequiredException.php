<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

/**
 * The token proves that an email arrived, not who is in front of the screen.
 */
final class SignInRequiredException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Sign in with the account of the invited email, then accept the invitation.');
    }
}
