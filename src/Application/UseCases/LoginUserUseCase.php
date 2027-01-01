<?php

declare(strict_types=1);

namespace Libok\Application\UseCases;

use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\PasswordService;

class LoginUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly PasswordService $passwordService = new PasswordService(),
    ) {
    }

    /**
     * Needs a transaction: the account stays locked until the session is saved. The caller
     * refuses an account whose email is not confirmed yet.
     */
    public function execute(string $email, #[\SensitiveParameter] string $password): ?User
    {
        $user = $this->userRepository->findByEmail(strtolower(trim($email)));
        $hash = $user !== null ? $user->getPassword() : PasswordService::DUMMY_HASH;
        $ok = $this->passwordService->verify($password, $hash);
        if ($user === null || !$ok) {
            return null;
        }

        // A reset made at this moment ends every session: none may start from the old password.
        $user = $this->userRepository->findForUpdate($user->getId());

        return $user !== null && $user->isActive() && $user->getPassword() === $hash ? $user : null;
    }
}
