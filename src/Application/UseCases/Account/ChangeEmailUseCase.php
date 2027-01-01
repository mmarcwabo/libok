<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Application\Contracts\RateLimiterInterface;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;

/**
 * The address changes when its owner opens the link sent to the new one.
 */
final class ChangeEmailUseCase
{
    public const REQUESTED = 'account.email_change_requested';
    public const CHANGED = 'account.email_changed';

    public function __construct(
        private readonly CurrentPassword $currentPassword,
        private readonly UserRepositoryInterface $users,
        private readonly AccountTokenRepositoryInterface $tokens,
        private readonly OutboxWriterInterface $outbox,
        private readonly RateLimiterInterface $limiter,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function request(string $userId, #[\SensitiveParameter] string $password, string $email): void
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('A valid email is required.');
        }
        $this->entityManager->getConnection()->transactional(function () use ($userId, $password, $email): void {
            $user = $this->currentPassword->check($userId, $password);
            // Otherwise whoever chose the password could move the account to an address of
            // theirs, and its owner could never get it back.
            if (!$user->isPasswordSetByOwner()) {
                throw new OwnPasswordRequiredException();
            }
            if ($email === $user->getEmail()) {
                throw new \InvalidArgumentException('This is already your email.');
            }
            if ($this->users->findByEmail($email) !== null) {
                throw new \InvalidArgumentException('User with this email already exists.');
            }
            // The address may belong to someone who did not ask for anything.
            $emails = $this->limiter->consume('account-link:' . AccountTokenPurpose::EMAIL_CHANGE->value . ":{$email}", RequestAccountLinkUseCase::PER_EMAIL, RequestAccountLinkUseCase::WINDOW);
            if (!$emails->allowed) {
                throw new TooManyAttemptsException($emails->retryAfter);
            }
            $token = new AccountToken($user, AccountTokenPurpose::EMAIL_CHANGE, $email);
            $this->tokens->replace($token);
            $this->outbox->append(self::REQUESTED, ['token_id' => $token->getId()], $token->getId());
        });
    }

    /**
     * The person must be signed in: a link sent to a mistyped address would otherwise give
     * the account to whoever reads it.
     *
     * @return bool false if the link cannot be used by this account
     */
    public function confirm(string $userId, #[\SensitiveParameter] string $token): bool
    {
        return $this->entityManager->getConnection()->transactional(function () use ($userId, $token): bool {
            $open = $this->tokens->open($token, AccountTokenPurpose::EMAIL_CHANGE);
            if ($open === null || $open->getUser()->getId() !== $userId) {
                return false;
            }
            $user = $open->getUser();
            $previous = $user->getEmail();
            $user->setEmail($open->getEmail());
            // Shown for the previous address only: the account may have been handed over.
            $user->forgetWhoSetPassword();
            // Refuses an address that someone took meanwhile.
            $this->users->save($user);
            // Also a password link sent to the previous address.
            $this->tokens->deleteAll($userId);
            $this->outbox->append(self::CHANGED, ['user_id' => $userId, 'previous_email' => $previous], $userId);

            return true;
        });
    }
}
