<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

final class OwnPasswordRequiredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Choose your own password first, with the link of "forgotten password".');
    }
}
