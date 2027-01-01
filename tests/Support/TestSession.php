<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Libok\Application\UseCases\Auth\SessionService;
use Libok\Infrastructure\Services\JwtService;
use Ramsey\Uuid\Uuid;

final class TestSession
{
    /** Written with SQL, so that nothing is left in an entity manager under test. */
    public static function open(Connection $connection, string $userId): string
    {
        $id = Uuid::uuid4()->toString();
        $now = new \DateTimeImmutable();
        $connection->insert('user_sessions', [
            'id' => $id,
            'user_id' => $userId,
            'created_at' => $now,
            'last_used_at' => $now,
            'expires_at' => $now->modify('+1 day'),
        ], array_fill_keys(['created_at', 'last_used_at', 'expires_at'], Types::DATETIMETZ_IMMUTABLE));

        return $id;
    }

    /** @param list<string> $roles */
    public static function accessToken(Connection $connection, string $userId, array $roles = []): string
    {
        return (new JwtService())->issueAccessToken($userId, $roles, [SessionService::CLAIM => self::open($connection, $userId)]);
    }
}
