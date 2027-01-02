<?php

declare(strict_types=1);

namespace Libok\Application\Contracts;

use Libok\Domain\Enums\AccountTokenPurpose;

/**
 * Replace it to change the texts, the language or the addresses of the pages.
 */
interface AccountMailerInterface
{
    /**
     * Must send now, or throw: a token must not wait in a queue.
     */
    public function sendLink(
        AccountTokenPurpose $purpose,
        string $to,
        string $name,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void;

    /**
     * To the address the account had before.
     */
    public function sendEmailChanged(string $to, string $name): void;

    /**
     * So that the person notices if it was someone else.
     */
    public function sendTwoFactorChanged(string $to, string $name, bool $isOn): void;
}
