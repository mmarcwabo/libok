<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\PasswordService;

/**
 * Keeps the session it is asked from and ends the others. It does not show who chose the
 * password: an administrator who knows the current one could do the same.
 */
final class ChangePasswordUseCase
{
    public function __construct(
        private readonly CurrentPassword $currentPassword,
        private readonly UserRepositoryInterface $users,
        private readonly AccountTokenRepositoryInterface $tokens,
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly PasswordService $passwords,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(
        string $userId,
        string $sessionId,
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] string $new,
    ): void {
        $this->entityManager->getConnection()->transactional(function () use ($userId, $sessionId, $current, $new): void {
            $user = $this->currentPassword->check($userId, $current);
            $user->setPassword($this->passwords->hash($new));
            $this->users->save($user);
            $this->tokens->deleteAll($userId);
            $this->sessions->endAll($userId, $sessionId);
        });
    }
}
