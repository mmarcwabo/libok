<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Ends a membership. The person's account is kept.
 */
final class RemoveMemberUseCase
{
    public function __construct(private readonly OrganizationMembershipRepositoryInterface $memberships)
    {
    }

    public function execute(UserAdministrator $actor, string $userId): bool
    {
        $membership = $this->memberships->findInOrganization($actor->requireOrganization()->getId(), $userId);
        if ($membership === null) {
            return false;
        }

        $actor->assertCanManage($membership);
        $membership->setStatus(MembershipStatus::REMOVED);
        $membership->setDefault(false);
        $this->memberships->save($membership);

        return true;
    }
}
