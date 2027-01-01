<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Application\UseCases\LoginUserUseCase;
use Libok\Framework\Resources\UserResource;

class LoginUseCase
{
    public function __construct(
        private readonly LoginUserUseCase $loginUser,
        private readonly SessionService $sessions,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, user: array<string, mixed>}
     */
    public function execute(array $data, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';
        $user = is_string($email) && mb_check_encoding($email, 'UTF-8') && is_string($password)
            ? $this->loginUser->execute($email, $password)
            : null;
        if ($user === null) {
            throw new \InvalidArgumentException('Invalid credentials.');
        }
        if ($user->isEmailConfirmationPending()) {
            throw new EmailNotConfirmedException();
        }

        return $this->sessions->issueTokens($this->sessions->open($user, $ipAddress, $userAgent))
            + ['user' => UserResource::toArray($user)];
    }
}
