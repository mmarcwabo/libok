<?php

declare(strict_types=1);

namespace Libok\Framework\Resources;

use Libok\Domain\Entities\UserSession;

final class SessionResource
{
    /**
     * @return array{id: string, current: bool, ip_address: string|null, user_agent: string|null, created_at: string, last_used_at: string, expires_at: string}
     */
    public static function toArray(UserSession $session, string $currentId): array
    {
        return [
            'id' => $session->getId(),
            'current' => $session->getId() === $currentId,
            'ip_address' => $session->getIpAddress(),
            'user_agent' => $session->getUserAgent(),
            'created_at' => $session->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'last_used_at' => $session->getLastUsedAt()->format(\DateTimeInterface::ATOM),
            'expires_at' => $session->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
