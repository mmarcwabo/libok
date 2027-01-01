<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Who may invite with which role. Asked when the invitation is made, sent again, and
 * accepted: someone who was removed or demoted must not bring people in.
 */
final class InvitationAuthority
{
    public function __construct(
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly AccessResolver $access,
        private readonly RoleSelector $roles,
    ) {
    }

    /**
     * Call it inside the transaction that uses the role.
     *
     * @param string|MembershipRole $role the id of a custom role, or a built-in role
     */
    public function select(UserAdministrator $inviter, string|MembershipRole $role): MembershipRole|OrganizationRole
    {
        $inviter->assertCanInvite();
        if ($role !== MembershipRole::MEMBER) {
            $inviter->assertCanChooseRoles();
        }

        return $this->roles->select($inviter, $role);
    }

    /**
     * Null if the person who invited may no longer give this role. The current organization
     * must be the one of the invitation.
     */
    public function roleOf(OrganizationInvitation $invitation, Organization $organization): MembershipRole|OrganizationRole|null
    {
        try {
            $inviter = $this->inviter($invitation->getInvitedBy(), $organization);

            return $inviter === null ? null : $this->select($inviter, $invitation->getRoleId() ?? $invitation->getRole());
        } catch (\DomainException|\InvalidArgumentException) {
            return null;
        }
    }

    private function inviter(User $user, Organization $organization): ?UserAdministrator
    {
        if ($user->getStatus() !== User::STATUS_ACTIVE) {
            return null;
        }
        if ($user->isPlatformAdministrator()) {
            return UserAdministrator::platform($this->access->forPlatformAdministrator(), $organization);
        }
        $membership = $this->memberships->findInOrganizationForUpdate($organization->getId(), $user->getId());

        return $membership !== null && $membership->isActive()
            ? UserAdministrator::member($this->access->forMembership($membership), $membership)
            : null;
    }
}
