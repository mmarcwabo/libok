<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Role;

use Libok\Application\Authorization\PermissionCatalog;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class CreateRoleUseCase
{
    public function __construct(
        private readonly OrganizationRoleRepositoryInterface $roles,
        private readonly PermissionCatalog $catalog,
    ) {
    }

    /**
     * @param list<string> $permissions
     */
    public function execute(
        UserAdministrator $actor,
        string $name,
        MembershipRole $level,
        array $permissions,
    ): OrganizationRole {
        $unknown = array_diff($permissions, $this->catalog->all());
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown permission.');
        }
        $actor->assertCanDefineRole($level, $permissions);
        $role = new OrganizationRole($actor->requireOrganization()->getId(), $name, $level, $permissions);
        $this->roles->save($role);

        return $role;
    }
}
