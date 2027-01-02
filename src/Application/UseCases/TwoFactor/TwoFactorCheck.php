<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

use Libok\Application\Contracts\CacheStoreInterface;
use Libok\Domain\Entities\TwoFactor;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Infrastructure\Services\AuditLogService;
use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\SecretUnreadableException;
use Libok\Infrastructure\Services\TotpService;
use Psr\Log\LoggerInterface;

/**
 * Checks a code of the app or a recovery code. Only a right code resets the count of wrong
 * ones: someone who has the password alone cannot.
 */
final class TwoFactorCheck
{
    public const FAILURES = 5;
    public const WINDOW = 900;
    private const PAUSE = 900;

    public function __construct(
        private readonly TwoFactorRepositoryInterface $repository,
        private readonly SecretCipher $cipher,
        private readonly TotpService $totp,
        private readonly CacheStoreInterface $cache,
        private readonly AuditLogService $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The caller holds the lock on the account, in a transaction that also saves what the
     * code is for. Then a code works once.
     *
     * @return bool whether it was a recovery code
     *
     * @throws WrongCodeException
     * @throws TwoFactorPausedException
     * @throws TwoFactorUnavailableException
     */
    public function check(TwoFactor $twoFactor, #[\SensitiveParameter] string $code): bool
    {
        $userId = $twoFactor->getUser()->getId();
        $left = (int) $this->cache->get($this->pause($userId), 0) - time();
        if ($left > 0) {
            throw new TwoFactorPausedException($userId, $left);
        }
        $code = (string) preg_replace('/\s+/', '', $code);
        $isFromApp = preg_match('/^\d{6}$/D', $code) === 1;
        // Before the count: without the key nothing is compared, so nothing was wrong.
        $secret = $isFromApp ? $this->secretOf($twoFactor) : '';
        $number = $this->cache->increment($this->failures($userId), self::WINDOW);
        if (!($isFromApp ? $this->matches($twoFactor, $secret, $code) : $twoFactor->useRecoveryCode($code))) {
            if ($number < self::FAILURES) {
                throw new WrongCodeException();
            }
            $this->cache->set($this->pause($userId), time() + self::PAUSE, self::PAUSE);

            throw new TwoFactorPausedException($userId, self::PAUSE, true);
        }
        $this->repository->save($twoFactor);
        $this->clear($userId);

        return !$isFromApp;
    }

    /**
     * Without the count, for the first code of a new secret: whoever asks was just shown it.
     *
     * @throws TwoFactorUnavailableException
     */
    public function isRight(TwoFactor $twoFactor, #[\SensitiveParameter] string $code): bool
    {
        return $this->matches($twoFactor, $this->secretOf($twoFactor), $code);
    }

    private function secretOf(TwoFactor $twoFactor): string
    {
        try {
            return $this->cipher->decrypt($twoFactor->getSecret(), TwoFactor::contextOf($twoFactor->getUser()->getId()));
        } catch (SecretUnreadableException $error) {
            $this->logger->error('Two-factor secret cannot be read', ['user_id' => $twoFactor->getUser()->getId(), 'exception' => $error]);

            throw new TwoFactorUnavailableException($error);
        }
    }

    private function matches(TwoFactor $twoFactor, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): bool
    {
        $counter = $this->totp->verify($secret, $code, $twoFactor->getLastCounter());
        if ($counter === null) {
            return false;
        }
        $twoFactor->useCounter($counter);

        return true;
    }

    public function clear(string $userId): void
    {
        $this->cache->delete($this->failures($userId));
        $this->cache->delete($this->pause($userId));
    }

    /** After the refused request is rolled back. */
    public function recordPause(string $userId, string $ipAddress, string $userAgent): void
    {
        $this->audit->log(
            userId: $userId,
            action: 'security.two_factor_paused',
            objectType: 'users',
            objectId: $userId,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }

    private function failures(string $userId): string
    {
        return 'two-factor-failures:' . $userId;
    }

    private function pause(string $userId): string
    {
        return 'two-factor-pause:' . $userId;
    }
}
