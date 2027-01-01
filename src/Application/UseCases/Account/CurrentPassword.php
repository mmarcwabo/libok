<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Libok\Application\Contracts\RateLimiterInterface;
use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\PasswordService;

/**
 * A session left open, or stolen, is not enough to take over an account.
 */
final class CurrentPassword
{
    private const ATTEMPTS = 10;
    private const WINDOW = 900;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordService $passwords,
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    /**
     * @return User the account, locked until the transaction ends
     *
     * @throws WrongPasswordException
     * @throws TooManyAttemptsException
     */
    public function check(string $userId, #[\SensitiveParameter] string $password): User
    {
        $attempt = $this->limiter->consume("current-password:{$userId}", self::ATTEMPTS, self::WINDOW);
        if (!$attempt->allowed) {
            throw new TooManyAttemptsException($attempt->retryAfter);
        }
        $user = $this->users->findForUpdate($userId);
        if ($user === null || !$this->passwords->verify($password, $user->getPassword())) {
            throw new WrongPasswordException();
        }

        return $user;
    }
}
