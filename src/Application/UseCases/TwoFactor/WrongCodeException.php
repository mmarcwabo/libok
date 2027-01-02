<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

/**
 * Wrong, or used before.
 */
final class WrongCodeException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This code is wrong or was used. Wait for the next one.');
    }
}
