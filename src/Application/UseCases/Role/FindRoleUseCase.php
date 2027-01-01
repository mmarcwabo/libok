<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Role;

use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class FindRoleUseCase
{
    public function __construct(private readonly OrganizationRoleRepositoryInterface $roles)
    {
    }

    public function execute(string $id): ?OrganizationRole
    {
        return $this->roles->findById($id);
    }
}
