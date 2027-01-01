<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Role;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\PermissionCatalog;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class UpdateRoleUseCase
{
    public function __construct(
        private readonly OrganizationRoleRepositoryInterface $roles,
        private readonly PermissionCatalog $catalog,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Null arguments keep the current value. Permissions are replaced as a whole.
     *
     * @param list<string>|null $permissions
     */
    public function execute(UserAdministrator $actor, string $id, ?string $name, ?array $permissions): ?OrganizationRole
    {
        $this->entityManager->beginTransaction();
        try {
            $role = $this->roles->findForUpdate($id);
            if ($role !== null) {
                $current = $role->getPermissions();
                $permissions ??= $current;
                $added = array_values(array_diff($permissions, $current));
                if (array_diff($added, $this->catalog->all()) !== []) {
                    throw new \InvalidArgumentException('Unknown permission.');
                }
                // Keeping a permission the actor does not have gives nobody anything new.
                $actor->assertCanDefineRole($role->getLevel(), $added);
                $role->change($name ?? $role->getName(), $permissions);
                $this->roles->save($role);
            }
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $role;
    }
}
