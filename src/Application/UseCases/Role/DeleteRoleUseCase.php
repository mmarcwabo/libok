<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Role;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class DeleteRoleUseCase
{
    public function __construct(
        private readonly OrganizationRoleRepositoryInterface $roles,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws \InvalidArgumentException if a member or an invitation still has the role
     */
    public function execute(UserAdministrator $actor, string $id): bool
    {
        $this->entityManager->beginTransaction();
        try {
            $role = $this->roles->findForUpdate($id);
            if ($role !== null) {
                $actor->assertCanDefineRole($role->getLevel(), []);
                if ($this->roles->isUsed($role)) {
                    throw new \InvalidArgumentException('Members or invitations still have this role.');
                }
                $this->roles->delete($role);
            }
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $role !== null;
    }
}
