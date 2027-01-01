<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Enums\AccountTokenPurpose;

interface AccountTokenRepositoryInterface
{
    /**
     * Locks the account, then its token, until the transaction ends. Null if the link is
     * unknown, used, replaced or expired, or if the account is not active.
     */
    public function open(#[\SensitiveParameter] string $token, AccountTokenPurpose $purpose): ?AccountToken;

    /** The same locks, for the worker. */
    public function findForUpdate(string $id): ?AccountToken;

    /** Takes the place of the earlier one with the same purpose. */
    public function replace(AccountToken $token): void;

    public function save(AccountToken $token): void;

    public function deleteAll(string $userId, ?AccountTokenPurpose $purpose = null): void;
}
