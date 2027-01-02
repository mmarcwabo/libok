<?php

declare(strict_types=1);

namespace Tests\Support;

use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Domain\Enums\AccountTokenPurpose;

final class RecordingAccountMailer implements AccountMailerInterface
{
    /** @var list<array{purpose: AccountTokenPurpose, to: string, name: string, token: string}> */
    public array $links = [];
    /** @var list<string> */
    public array $notices = [];

    public function sendLink(AccountTokenPurpose $purpose, string $to, string $name, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->links[] = ['purpose' => $purpose, 'to' => $to, 'name' => $name, 'token' => $token];
    }

    public function sendTwoFactorChanged(string $to, string $name, bool $isOn): void
    {
        $this->notices[] = $to . ($isOn ? ' on' : ' off');
    }

    public function sendEmailChanged(string $to, string $name): void
    {
        $this->notices[] = $to;
    }
}
