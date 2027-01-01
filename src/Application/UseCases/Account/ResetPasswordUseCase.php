<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\PasswordService;

/**
 * The only way, with an invitation or a sign-up, to show that the owner chose the password:
 * the link went to their address.
 */
final class ResetPasswordUseCase
{
    public function __construct(
        private readonly AccountTokenRepositoryInterface $tokens,
        private readonly UserRepositoryInterface $users,
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly PasswordService $passwords,
        private readonly SignInGuard $signIn,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return User|null null if the link cannot be used
     */
    public function execute(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): ?User
    {
        return $this->entityManager->getConnection()->transactional(function () use ($token, $password): ?User {
            $open = $this->tokens->open($token, AccountTokenPurpose::PASSWORD_RESET);
            if ($open === null) {
                return null;
            }
            $user = $open->getUser();
            $user->setPassword($this->passwords->hash($password));
            $user->markPasswordSetByOwner();
            $user->confirmEmail();
            $this->users->save($user);
            // Also a change of email that someone else may have asked for.
            $this->tokens->deleteAll($user->getId());
            $this->sessions->endAll($user->getId());
            $this->signIn->clear($user->getEmail());

            return $user;
        });
    }
}
