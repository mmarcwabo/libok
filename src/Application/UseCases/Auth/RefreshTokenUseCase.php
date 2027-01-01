<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Domain\Entities\RefreshToken;
use Libok\Domain\Repositories\RefreshTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\JwtService;

class RefreshTokenUseCase
{
    /** Two tabs may renew at the same moment. Later than this, a used token was copied. */
    private const SAME_MOMENT = '-10 seconds';

    public function __construct(
        private readonly JwtService $jwtService,
        private readonly RefreshTokenRepositoryInterface $refreshTokenRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserSessionRepositoryInterface $sessionRepository,
        private readonly SessionService $sessions,
    ) {
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int}
     *
     * @throws SessionTokenReusedException
     * @throws SessionRenewedElsewhereException
     */
    public function execute(string $rawToken): array
    {
        try {
            $payload = $this->jwtService->decodeRefreshToken($rawToken);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Invalid or expired refresh token.', 0, $e);
        }

        $userId = is_string($payload['sub'] ?? null) ? $payload['sub'] : '';
        $user = $this->userRepository->findForUpdate($userId);
        // Read once the account is locked, so that one token renews a session once.
        $refreshToken = $this->refreshTokenRepository->findByTokenHash(RefreshToken::hashToken($rawToken));
        if ($user === null || !$user->isActive() || $refreshToken === null || $refreshToken->getUser()->getId() !== $userId) {
            throw new \RuntimeException('Invalid or expired refresh token.');
        }

        $sessionId = $refreshToken->getSession()->getId();
        $revokedAt = $refreshToken->getRevokedAt();
        if ($revokedAt !== null) {
            throw $revokedAt > new \DateTimeImmutable(self::SAME_MOMENT)
                ? new SessionRenewedElsewhereException()
                : new SessionTokenReusedException($sessionId, $userId);
        }
        $session = $this->sessionRepository->findActive($sessionId, $userId);
        if ($session === null || $refreshToken->isExpired()) {
            throw new \RuntimeException('Invalid or expired refresh token.');
        }

        $this->refreshTokenRepository->deleteExpiredOf($sessionId);
        $refreshToken->revoke();
        $this->refreshTokenRepository->save($refreshToken);

        return $this->sessions->issueTokens($session);
    }
}
