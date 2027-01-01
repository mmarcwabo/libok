<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\OrganizationMembership;

/**
 * Removed memberships are ended: no method here returns or counts them.
 */
interface OrganizationMembershipRepositoryInterface
{
    public function findInOrganization(string $organizationId, string $userId): ?OrganizationMembership;

    /**
     * @param 'asc'|'desc' $direction
     * @return list<OrganizationMembership>
     */
    public function paginateInOrganization(
        string $organizationId,
        int $page,
        int $perPage,
        string $sortField,
        string $direction,
    ): array;

    public function countInOrganization(string $organizationId): int;

    public function belongsToAnotherOrganization(string $userId, string $organizationId): bool;

    public function save(OrganizationMembership $membership): void;
}
