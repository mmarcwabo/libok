<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\TwoFactor;

/**
 * Lock the account (UserRepositoryInterface::findForUpdate) before changing or using one.
 */
interface TwoFactorRepositoryInterface
{
    /** As stored now, confirmed or not. */
    public function find(string $userId): ?TwoFactor;

    public function save(TwoFactor $twoFactor): void;

    public function delete(string $userId): void;

    /** @return list<string> the accounts that have one */
    public function userIds(): array;
}
