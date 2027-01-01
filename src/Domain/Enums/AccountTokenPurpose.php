<?php

declare(strict_types=1);

namespace Libok\Domain\Enums;

/**
 * What a link sent by email allows.
 */
enum AccountTokenPurpose: string
{
    case PASSWORD_RESET = 'password_reset';
    /** A new sign-up shows that the address is theirs. */
    case EMAIL_CONFIRMATION = 'email_confirmation';
    /** Sent to the new address of an existing account. */
    case EMAIL_CHANGE = 'email_change';

    public function validFor(): string
    {
        return $this === self::PASSWORD_RESET ? '+1 hour' : '+24 hours';
    }
}
