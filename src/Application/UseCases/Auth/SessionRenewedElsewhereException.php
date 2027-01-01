<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

/**
 * Two requests of one browser renewed the session at the same moment.
 */
final class SessionRenewedElsewhereException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The session was just renewed by another request. Use its cookies.');
    }
}
