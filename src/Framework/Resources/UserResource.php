<?php

declare(strict_types=1);

namespace Libok\Framework\Resources;

use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;

final class UserResource
{
    /**
     * The user as seen from one organization, with the role held there.
     *
     * @return array<string, mixed>
     */
    public static function fromMembership(OrganizationMembership $membership): array
    {
        return self::toArray($membership->getUser()) + [
            'organization_role' => $membership->getRole()->value,
            'organization_role_id' => $membership->getRoleId(),
        ];
    }

    /**
     * @return array{id: string, name: string, email: string, status: string, roles: list<string>, created_at: string}
     */
    public static function toArray(User $user): array
    {
        return [
            'id' => $user->getId(),
            'name' => $user->getName(),
            'email' => $user->getEmail(),
            'status' => $user->getStatus(),
            'roles' => $user->getRoleNames(),
            'created_at' => $user->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
