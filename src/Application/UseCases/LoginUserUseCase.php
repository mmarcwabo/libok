<?php

declare(strict_types=1);

namespace Libok\Application\UseCases;

use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Application\UseCases\Auth\SignInPausedException;
use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\PasswordService;

class LoginUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly PasswordService $passwordService,
        private readonly SignInGuard $guard,
    ) {
    }

    /**
     * Needs a transaction: the account stays locked until the session is saved. The caller
     * refuses an account whose email is not confirmed yet.
     *
     * @throws SignInPausedException
     */
    public function execute(string $email, #[\SensitiveParameter] string $password): ?User
    {
        $email = SignInGuard::normalise($email);
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->passwordService->verifyAgainstDummy($password);

            return null;
        }
        $number = $this->guard->attempt($email);
        $user = $this->userRepository->findByEmail($email);
        $hash = $user !== null ? $user->getPassword() : PasswordService::DUMMY_HASH;
        $ok = $this->passwordService->verify($password, $hash);
        if ($user === null || !$ok) {
            $this->guard->failed($email, $number);

            return null;
        }
        $this->guard->clear($email);

        // A reset made at this moment ends every session: none may start from the old password.
        $user = $this->userRepository->findForUpdate($user->getId());

        return $user !== null && $user->isActive() && $user->getPassword() === $hash ? $user : null;
    }
}
