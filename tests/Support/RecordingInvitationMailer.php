<?php

declare(strict_types=1);

namespace Tests\Support;

use Libok\Application\Contracts\InvitationMailerInterface;

final class RecordingInvitationMailer implements InvitationMailerInterface
{
    /** @var list<array{to: string, organization: string, token: string}> */
    public array $sent = [];
    public bool $fails = false;

    public function sendInvitation(string $to, string $organizationName, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->sent[] = ['to' => $to, 'organization' => $organizationName, 'token' => $token];
        if ($this->fails) {
            throw new \RuntimeException('No mail server.');
        }
    }
}
