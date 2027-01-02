<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Application\UseCases\LoginUserUseCase;
use Libok\Application\UseCases\TwoFactor\TwoFactorRequiredException;
use Libok\Application\UseCases\TwoFactor\TwoFactorSignIn;
use Libok\Domain\Entities\UserSession;
use Libok\Framework\Resources\UserResource;

class LoginUseCase
{
    public function __construct(
        private readonly LoginUserUseCase $loginUser,
        private readonly SessionService $sessions,
        private readonly TwoFactorSignIn $twoFactor,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, user: array<string, mixed>}
     *
     * @throws TwoFactorRequiredException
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

        return $this->tokensOf($this->twoFactor->open($user, $ipAddress, $userAgent));
    }

    /**
     * The second step, after TwoFactorRequiredException.
     *
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, user: array<string, mixed>}
     */
    public function complete(
        #[\SensitiveParameter] string $challenge,
        #[\SensitiveParameter] string $code,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return $this->tokensOf($this->twoFactor->complete($challenge, $code, $ipAddress, $userAgent));
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, user: array<string, mixed>}
     */
    private function tokensOf(UserSession $session): array
    {
        return $this->sessions->issueTokens($session) + ['user' => UserResource::toArray($session->getUser())];
    }
}
