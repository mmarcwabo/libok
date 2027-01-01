<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

final class FindMemberUseCase
{
    public function __construct(private readonly OrganizationMembershipRepositoryInterface $memberships)
    {
    }

    public function execute(UserAdministrator $actor, string $userId): ?OrganizationMembership
    {
        return $this->memberships->findInOrganization($actor->requireOrganization()->getId(), $userId);
    }
}
