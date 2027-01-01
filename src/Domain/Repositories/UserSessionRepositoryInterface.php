<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\UserSession;

/**
 * Lock the account (UserRepositoryInterface::findForUpdate) before changing its sessions:
 * always in that order, so that two requests never wait for each other.
 */
interface UserSessionRepositoryInterface
{
    /** Not ended, not expired, and of this account. */
    public function findActive(string $id, string $userId): ?UserSession;

    /**
     * @return list<UserSession> the most recently used first
     */
    public function findAllActive(string $userId): array;

    public function save(UserSession $session): void;

    /** @return bool false if the account has no such session */
    public function end(string $id, string $userId): bool;

    /** @return int how many were ended */
    public function endAll(string $userId, ?string $exceptId = null): int;

    public function deleteExpired(string $userId): void;
}
