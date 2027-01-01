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
     * Reads the latest state and keeps others from changing it until the transaction ends.
     */
    public function findInOrganizationForUpdate(string $organizationId, string $userId): ?OrganizationMembership;

    /**
     * For the person themselves, before an organization is chosen.
     *
     * @return list<OrganizationMembership>
     */
    public function findActiveOfUser(string $userId): array;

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
