<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Domain\Entities\RefreshToken;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Repositories\RefreshTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\AuditLogService;
use Libok\Infrastructure\Services\JwtService;
use Ramsey\Uuid\Uuid;

/**
 * Starts, renews and ends sessions. Each method that changes one needs a transaction.
 */
final class SessionService
{
    /** The access token names its session with this claim. */
    public const CLAIM = 'sid';

    public function __construct(
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly RefreshTokenRepositoryInterface $refreshTokens,
        private readonly UserRepositoryInterface $users,
        private readonly JwtService $jwt,
        private readonly AuditLogService $audit,
    ) {
    }

    /**
     * The caller holds the lock on the account. To sign someone in, use TwoFactorSignIn: it
     * asks for the second factor first.
     */
    public function open(User $user, ?string $ipAddress, ?string $userAgent, bool $twoFactor = false): UserSession
    {
        $this->sessions->deleteExpired($user->getId());
        $session = new UserSession($user, $this->expiry(), $ipAddress, $userAgent);
        $session->setTwoFactor($twoFactor);
        $this->sessions->save($session);

        return $session;
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    public function issueTokens(UserSession $session): array
    {
        $user = $session->getUser();
        $session->renew($this->expiry());
        $this->sessions->save($session);

        $raw = $this->jwt->issueRefreshToken($user->getId());
        $refreshToken = new RefreshToken();
        $refreshToken->setId(Uuid::uuid4()->toString());
        $refreshToken->setUser($user);
        $refreshToken->setSession($session);
        $refreshToken->setTokenHash(RefreshToken::hashToken($raw));
        $refreshToken->setExpiresAt($session->getExpiresAt());
        $refreshToken->setCreatedAt(new \DateTimeImmutable());
        $this->refreshTokens->save($refreshToken);

        return [
            'access_token' => $this->jwt->issueAccessToken($user->getId(), $user->getRoleNames(), [self::CLAIM => $session->getId()]),
            'refresh_token' => $raw,
            'token_type' => 'Bearer',
            'expires_in' => $this->jwt->getAccessTtl(),
        ];
    }

    public function end(string $sessionId, string $userId): bool
    {
        $this->users->findForUpdate($userId);

        return $this->sessions->end($sessionId, $userId);
    }

    /**
     * Two people hold the same token, and nobody can tell which one is the owner.
     */
    public function endStolen(string $sessionId, string $userId, string $ipAddress, string $userAgent): void
    {
        if ($this->end($sessionId, $userId)) {
            $this->audit->log(
                userId: $userId,
                action: 'security.session_token_reused',
                objectType: 'user_sessions',
                objectId: $sessionId,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );
        }
    }

    private function expiry(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('+' . $this->jwt->getRefreshTtl() . ' seconds');
    }
}
