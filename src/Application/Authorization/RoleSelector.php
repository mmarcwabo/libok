<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;

/**
 * Turns a requested role into one the actor may give. Call it inside the transaction that
 * saves the membership: a custom role stays locked until then, so it cannot gain
 * permissions or disappear in between.
 */
final class RoleSelector
{
    public function __construct(
        private readonly OrganizationRoleRepositoryInterface $roles,
        private readonly AccessResolver $access,
    ) {
    }

    /**
     * @param string|MembershipRole $requested the id of a custom role, or a built-in role
     */
    public function select(UserAdministrator $actor, string|MembershipRole $requested): MembershipRole|OrganizationRole
    {
        $role = $requested instanceof MembershipRole ? $requested : $this->roles->findForUpdate($requested);
        if ($role === null) {
            throw new \InvalidArgumentException('Unknown organization role.');
        }
        $actor->assertCanGrant(
            $role instanceof MembershipRole ? $role : $role->getLevel(),
            $this->access->permissionsOf($role),
        );

        return $role;
    }
}
