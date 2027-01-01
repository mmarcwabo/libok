<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

/**
 * Only said to someone who gave the right password.
 */
final class EmailNotConfirmedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Confirm your email first, with the link that was sent to it.');
    }
}
