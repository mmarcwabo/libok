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
 * Authority comes from the membership role in the current organization. The only
 * platform-wide authority is User::ROLE_SUPER_ADMIN.
 */
final class UserAdministrator
{
    private function __construct(
        private readonly bool $platform,
        private readonly ?Organization $organization,
        private readonly ?MembershipRole $role,
    ) {
    }

    public static function platform(?Organization $organization = null): self
    {
        return new self(true, $organization, null);
    }

    public static function member(OrganizationMembership $membership): self
    {
        return new self(false, $membership->getOrganization(), $membership->getRole());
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

    public function assertCanGrant(MembershipRole $role): void
    {
        if (!$this->platform && ($this->role === null || !$this->role->outranks($role))) {
            throw new \DomainException('You cannot give a role equal to or higher than your own.');
        }
    }

    /**
     * @param list<string> $platformRoles
     */
    public function assertCanGrantPlatformRoles(array $platformRoles): void
    {
        if (!$this->platform && array_diff($platformRoles, [User::ROLE_MEMBER]) !== []) {
            throw new \DomainException('Only a platform administrator can give a platform role.');
        }
    }

    public function assertCanManage(OrganizationMembership $target): void
    {
        if ($this->platform) {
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
        if (!$this->platform
            && ($belongsToAnotherOrganization || array_diff($account->getRoleNames(), [User::ROLE_MEMBER]) !== [])) {
            throw new \DomainException('Only a platform administrator can change this account.');
        }
    }
}
