<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\OrganizationRole;

/**
 * Custom roles of the current organization.
 */
interface OrganizationRoleRepositoryInterface
{
    public function findById(string $id): ?OrganizationRole;

    /**
     * Reads the latest state and keeps others from changing it until the transaction ends.
     */
    public function findForUpdate(string $id): ?OrganizationRole;

    /** @return list<OrganizationRole> */
    public function findAll(): array;

    /** By a membership or an open invitation. */
    public function isUsed(OrganizationRole $role): bool;

    /**
     * @throws \InvalidArgumentException if the name already exists
     */
    public function save(OrganizationRole $role): void;

    public function delete(OrganizationRole $role): void;
}
