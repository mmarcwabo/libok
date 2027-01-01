<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\RefreshToken;

interface RefreshTokenRepositoryInterface
{
    /** Always read again from the database. */
    public function findByTokenHash(string $tokenHash): ?RefreshToken;

    public function save(RefreshToken $token): void;

    /** Ends the sessions of the account, and their access tokens with them. */
    public function revokeAllForUser(string $userId): void;

    /** What expired is not needed to recognise a token used twice. */
    public function deleteExpiredOf(string $sessionId): void;

    public function deleteExpired(): int;
}
