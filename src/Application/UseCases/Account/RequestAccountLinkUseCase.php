<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Application\Contracts\RateLimiterInterface;
use Libok\Domain\Enums\AccountTokenPurpose;

/**
 * For someone who is not signed in. The worker looks for the account, so the answer and the
 * time it takes are the same with or without one.
 */
final class RequestAccountLinkUseCase
{
    public const EVENT = 'account.link_requested';
    /** For each kind of link, so that one kind cannot use up the emails of another. */
    public const PER_EMAIL = 3;
    public const WINDOW = 3600;

    public function __construct(
        private readonly OutboxWriterInterface $outbox,
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    /**
     * Over the limit nothing is sent, and the caller is not told.
     */
    public function execute(AccountTokenPurpose $purpose, string $email): void
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('A valid email is required.');
        }
        if ($this->limiter->consume("account-link:{$purpose->value}:{$email}", self::PER_EMAIL, self::WINDOW)->allowed) {
            $this->outbox->append(self::EVENT, ['purpose' => $purpose->value, 'email' => $email]);
        }
    }
}
