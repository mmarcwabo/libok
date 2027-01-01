<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

final class TooManyInvitationsException extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Too many invitations. Please retry later.');
    }
}
