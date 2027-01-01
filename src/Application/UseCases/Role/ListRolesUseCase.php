<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Role;

use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

final class ListRolesUseCase
{
    public function __construct(private readonly OrganizationRoleRepositoryInterface $roles)
    {
    }

    /** @return list<OrganizationRole> */
    public function execute(): array
    {
        return $this->roles->findAll();
    }
}
