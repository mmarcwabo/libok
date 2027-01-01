<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Domain\Entities\RefreshToken;
use Libok\Domain\Repositories\RefreshTokenRepositoryInterface;

class LogoutUseCase
{
    public function __construct(
        private readonly RefreshTokenRepositoryInterface $refreshTokenRepository,
        private readonly SessionService $sessions,
    ) {
    }

    /**
     * Ends the session of this refresh token, and its access tokens with it.
     */
    public function execute(string $rawToken): void
    {
        $refreshToken = $this->refreshTokenRepository->findByTokenHash(RefreshToken::hashToken($rawToken));
        if ($refreshToken !== null) {
            $this->sessions->end($refreshToken->getSession()->getId(), $refreshToken->getUser()->getId());
        }
    }
}
