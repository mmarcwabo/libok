<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class AccessResolver
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly OrganizationRoleRepositoryInterface $roles,
    ) {
    }

    /**
     * Call it once the organization of the membership is the current one.
     */
    public function forMembership(OrganizationMembership $membership): Access
    {
        $roleId = $membership->getRoleId();
        if ($roleId === null) {
            return Access::to($this->permissionsOf($membership->getRole()));
        }
        $role = $this->roles->findById($roleId);

        // A role that cannot be read gives nothing. It must not fall back to a built-in one.
        return Access::to($role === null ? [] : $this->permissionsOf($role));
    }

    public function forPlatformAdministrator(): Access
    {
        return Access::platform($this->catalog);
    }

    /**
     * @return list<string>
     */
    public function permissionsOf(MembershipRole|OrganizationRole $role): array
    {
        return $role instanceof MembershipRole
            ? $this->catalog->ofBuiltInRole($role)
            : array_values(array_intersect($role->getPermissions(), $this->catalog->all()));
    }
}
