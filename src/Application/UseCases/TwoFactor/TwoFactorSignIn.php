<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

use Libok\Application\UseCases\Auth\SessionService;
use Libok\Domain\Entities\TwoFactor;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\AuditLogService;
use Libok\Infrastructure\Services\JwtService;

/**
 * The second step of a sign-in. Both methods need a transaction.
 */
final class TwoFactorSignIn
{
    public const SECONDS = 300;

    public function __construct(
        private readonly TwoFactorRepositoryInterface $repository,
        private readonly TwoFactorCheck $check,
        private readonly UserRepositoryInterface $users,
        private readonly SessionService $sessions,
        private readonly JwtService $jwt,
        private readonly AuditLogService $audit,
    ) {
    }

    /**
     * Opens a session, or asks for the code. The password was checked and the account is locked.
     *
     * @throws TwoFactorRequiredException
     */
    public function open(User $user, ?string $ipAddress, ?string $userAgent): UserSession
    {
        $twoFactor = $this->repository->find($user->getId());
        if ($twoFactor?->isActive() === true) {
            throw new TwoFactorRequiredException(
                $this->jwt->issueChallenge($user->getId(), self::fingerprint($twoFactor), self::SECONDS),
            );
        }

        return $this->sessions->open($user, $ipAddress, $userAgent);
    }

    /**
     * @throws ChallengeExpiredException
     * @throws WrongCodeException
     * @throws TwoFactorPausedException
     * @throws TwoFactorUnavailableException
     */
    public function complete(
        #[\SensitiveParameter] string $challenge,
        #[\SensitiveParameter] string $code,
        ?string $ipAddress,
        ?string $userAgent,
    ): UserSession {
        $claims = $this->jwt->decodeChallenge($challenge);
        $user = $claims === null ? null : $this->users->findForUpdate($claims['user_id']);
        $twoFactor = $user === null ? null : $this->repository->find($user->getId());
        if ($claims === null || $user === null || $twoFactor === null || !$twoFactor->isActive()
            || !$user->isActive()
            // The password was changed or reset since, or another app was set up.
            || !hash_equals(self::fingerprint($twoFactor), $claims['fingerprint'])
        ) {
            throw new ChallengeExpiredException();
        }
        if ($this->check->check($twoFactor, $code)) {
            $this->audit->log(
                userId: $user->getId(),
                action: 'security.recovery_code_used',
                objectType: 'users',
                objectId: $user->getId(),
                payload: ['left' => $twoFactor->countRecoveryCodes()],
                ipAddress: $ipAddress ?? 'unknown',
                userAgent: (string) $userAgent,
            );
        }

        return $this->sessions->open($user, $ipAddress, $userAgent, twoFactor: true);
    }

    private static function fingerprint(TwoFactor $twoFactor): string
    {
        return hash('sha256', $twoFactor->getUser()->getPassword() . '|' . $twoFactor->getSecret());
    }
}
