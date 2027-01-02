<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;

/**
 * Run by the worker. The token is made here, so neither the outbox nor the database holds it.
 * It is saved before sending, so the link works when it arrives. A retry makes another one.
 */
final class SendAccountLinkUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly AccountTokenRepositoryInterface $tokens,
        private readonly AccountMailerInterface $mailer,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Sends nothing if no account can use it.
     */
    public function toAddress(AccountTokenPurpose $purpose, string $email): void
    {
        $this->send(function () use ($purpose, $email): ?AccountToken {
            $found = $this->users->findByEmail($email);
            $user = $found === null ? null : $this->users->findForUpdate($found->getId());
            // The address may have changed while this waited for the lock.
            if ($user === null || !$user->isActive() || $user->getEmail() !== $email) {
                return null;
            }

            return $purpose === AccountTokenPurpose::EMAIL_CONFIRMATION && !$user->isEmailConfirmationPending()
                ? null
                : new AccountToken($user, $purpose, $email);
        });
    }

    /**
     * Sends nothing if the change was cancelled or asked for again since.
     */
    public function toNewAddress(string $tokenId): void
    {
        $this->send(fn (): ?AccountToken => $this->tokens->findForUpdate($tokenId));
    }

    public function noticeOfChange(string $userId, string $previousEmail): void
    {
        $this->mailer->sendEmailChanged($previousEmail, (string) $this->users->findById($userId)?->getName());
    }

    public function noticeOfTwoFactor(string $userId, bool $isOn): void
    {
        $user = $this->users->findById($userId);
        if ($user !== null) {
            $this->mailer->sendTwoFactorChanged($user->getEmail(), $user->getName(), $isOn);
        }
    }

    /**
     * @param callable(): ?AccountToken $find
     */
    private function send(callable $find): void
    {
        $link = $this->entityManager->getConnection()->transactional(function () use ($find): ?array {
            $token = $find();
            if ($token === null) {
                return null;
            }
            $secret = $token->issue();
            $this->entityManager->contains($token) ? $this->tokens->save($token) : $this->tokens->replace($token);

            return [$token, $token->getUser(), $secret];
        });
        if ($link === null) {
            return;
        }
        [$token, $user, $secret] = $link;
        $this->mailer->sendLink($token->getPurpose(), $token->getEmail(), $user->getName(), $secret, $token->getExpiresAt());
    }
}
