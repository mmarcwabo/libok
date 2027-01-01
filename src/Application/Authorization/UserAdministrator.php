<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;

/**
 * Who is administering users, where, and what their rank lets them do.
 *
 * Authority comes from the membership in the current organization: its permissions say what
 * the actor may do, its rank to whom. The only platform-wide authority is
 * User::ROLE_SUPER_ADMIN.
 */
final class UserAdministrator
{
    private function __construct(
        private readonly Access $access,
        private readonly ?Organization $organization,
        private readonly ?MembershipRole $role,
    ) {
    }

    public static function platform(Access $access, ?Organization $organization = null): self
    {
        return new self($access, $organization, null);
    }

    public static function member(Access $access, OrganizationMembership $membership): self
    {
        return new self($access, $membership->getOrganization(), $membership->getRole());
    }

    /**
     * Null only for a platform administrator who named no organization.
     */
    public function organization(): ?Organization
    {
        return $this->organization;
    }

    public function requireOrganization(): Organization
    {
        return $this->organization ?? throw new \LogicException('An organization is required.');
    }

    /**
     * Nobody gives what they do not have: neither rank nor permission.
     *
     * @param list<string> $permissions what the role allows
     */
    public function assertCanGrant(MembershipRole $level, array $permissions): void
    {
        if ($this->access->isPlatform()) {
            return;
        }
        if ($this->role === null || !$this->role->outranks($level)) {
            throw new \DomainException('You cannot give a role equal to or higher than your own.');
        }
        if (!$this->access->allowsAll($permissions)) {
            throw new \DomainException('You cannot give a permission you do not have.');
        }
    }

    /**
     * Choosing a role is a right of its own. A new member gets the lowest one without it.
     */
    public function assertCanChooseRoles(): void
    {
        if (!$this->access->allows('roles.assign')) {
            throw new \DomainException('You cannot assign roles.');
        }
    }

    public function assertCanInvite(): void
    {
        if (!$this->access->allows('users.invite')) {
            throw new \DomainException('You cannot invite people.');
        }
    }

    /**
     * @param list<string> $added permissions the role does not have yet
     */
    public function assertCanDefineRole(MembershipRole $level, array $added): void
    {
        if ($this->access->isPlatform()) {
            return;
        }
        if ($this->role === null || !$this->role->outranks($level)) {
            throw new \DomainException('You cannot manage a role of equal or higher rank.');
        }
        if (!$this->access->allowsAll($added)) {
            throw new \DomainException('You cannot give a permission you do not have.');
        }
    }

    /**
     * @param list<string> $platformRoles
     */
    public function assertCanGrantPlatformRoles(array $platformRoles): void
    {
        if (!$this->access->isPlatform() && array_diff($platformRoles, [User::ROLE_MEMBER]) !== []) {
            throw new \DomainException('Only a platform administrator can give a platform role.');
        }
    }

    public function assertCanManage(OrganizationMembership $target): void
    {
        if ($this->access->isPlatform()) {
            return;
        }
        if ($target->getUser()->isPlatformAdministrator()
            || $this->role === null
            || !$this->role->outranks($target->getRole())) {
            throw new \DomainException('You cannot manage a user of equal or higher rank.');
        }
    }

    /**
     * The name and email belong to the person's account, not to the organization. An
     * organization may edit them only while the account is not used anywhere else.
     */
    public function assertCanEditAccount(User $account, bool $belongsToAnotherOrganization): void
    {
        if (!$this->access->isPlatform()
            && ($belongsToAnotherOrganization || array_diff($account->getRoleNames(), [User::ROLE_MEMBER]) !== [])) {
            throw new \DomainException('Only a platform administrator can change this account.');
        }
    }
}
