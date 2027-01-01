<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

final class WrongPasswordException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The current password is wrong.');
    }
}
