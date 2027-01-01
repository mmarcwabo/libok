<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Auth;

use Libok\Application\Contracts\CacheStoreInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\AuditLogService;

/**
 * Pauses sign-in for an email after too many failures, from whatever address they come.
 * Sessions already open go on, and a password reset ends the pause.
 */
final class SignInGuard
{
    public const FAILURES = 10;
    private const WINDOW = 900;
    private const PAUSE = 900;

    public function __construct(
        private readonly CacheStoreInterface $cache,
        private readonly UserRepositoryInterface $users,
        private readonly AuditLogService $audit,
    ) {
    }

    /**
     * Counts before the password is checked, so that simultaneous tries cannot exceed the limit.
     *
     * @throws SignInPausedException
     */
    public function attempt(string $email): int
    {
        $left = (int) $this->cache->get($this->pause($email), 0) - time();
        if ($left > 0) {
            throw new SignInPausedException($left);
        }
        $number = $this->cache->increment($this->failures($email), self::WINDOW);
        if ($number > self::FAILURES) {
            throw new SignInPausedException(self::PAUSE);
        }

        return $number;
    }

    /**
     * @throws SignInPausedException
     */
    public function failed(string $email, int $number): void
    {
        if ($number >= self::FAILURES) {
            // The count stays, for tries that looked for a pause just before this. It ends before the pause does.
            $this->cache->set($this->pause($email), time() + self::PAUSE, self::PAUSE);

            throw new SignInPausedException(self::PAUSE, true);
        }
    }

    public function clear(string $email): void
    {
        $this->cache->delete($this->failures($email));
        $this->cache->delete($this->pause($email));
    }

    /**
     * Also for an email without an account: otherwise the time it takes would tell.
     */
    public function record(string $email, string $ipAddress, string $userAgent): void
    {
        $email = self::normalise($email);
        $userId = $this->users->findByEmail($email)?->getId();
        $this->audit->log(
            userId: $userId,
            action: 'security.sign_in_paused',
            objectType: 'users',
            objectId: $userId,
            payload: ['email' => $email],
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }

    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }

    private function failures(string $email): string
    {
        return 'sign-in-failures:' . $email;
    }

    private function pause(string $email): string
    {
        return 'sign-in-pause:' . $email;
    }
}
