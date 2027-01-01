<?php

declare(strict_types=1);

namespace Libok\Framework\Resources;

use Libok\Application\Authorization\PermissionCatalog;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Enums\MembershipRole;

final class RoleResource
{
    /**
     * @return array{id: string|null, name: string, level: string, built_in: bool, permissions: list<string>}
     */
    public static function toArray(OrganizationRole $role, PermissionCatalog $catalog): array
    {
        return [
            'id' => $role->getId(),
            'name' => $role->getName(),
            'level' => $role->getLevel()->value,
            'built_in' => false,
            'permissions' => array_values(array_intersect($role->getPermissions(), $catalog->all())),
        ];
    }

    /**
     * @return array{id: string|null, name: string, level: string, built_in: bool, permissions: list<string>}
     */
    public static function builtIn(MembershipRole $role, PermissionCatalog $catalog): array
    {
        return [
            'id' => null,
            'name' => $role->value,
            'level' => $role->value,
            'built_in' => true,
            'permissions' => $catalog->ofBuiltInRole($role),
        ];
    }
}
