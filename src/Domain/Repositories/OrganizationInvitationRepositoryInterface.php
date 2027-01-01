<?php

declare(strict_types=1);

namespace Libok\Domain\Repositories;

use Libok\Domain\Entities\OrganizationInvitation;

/**
 * Open invitations of the current organization.
 */
interface OrganizationInvitationRepositoryInterface
{
    /**
     * Reads the latest state and keeps others from changing it until the transaction ends.
     */
    public function findForUpdate(string $id): ?OrganizationInvitation;

    /**
     * For the person invited, before any organization is chosen. If the token is right, its
     * organization becomes the current one and the invitation is locked.
     */
    public function openByToken(string $token): ?OrganizationInvitation;

    /** @return list<OrganizationInvitation> newest first */
    public function paginate(int $page, int $perPage): array;

    public function countAll(): int;

    /**
     * @throws \InvalidArgumentException if this email already has an open invitation
     */
    public function save(OrganizationInvitation $invitation): void;

    public function delete(OrganizationInvitation $invitation): void;

    /**
     * Once the person is a member, or is removed, an older link must not work any more. To
     * avoid deadlocks, call it before locking or creating the account or the membership.
     */
    public function deleteByEmail(string $email): void;
}
