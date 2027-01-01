<?php

declare(strict_types=1);

namespace Libok\Application\Contracts;

/**
 * Replace it to change the text, the language or the address of the page that accepts.
 */
interface InvitationMailerInterface
{
    /**
     * Must send now, or throw: a token must not wait in a queue.
     */
    public function sendInvitation(
        string $to,
        string $organizationName,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void;
}
