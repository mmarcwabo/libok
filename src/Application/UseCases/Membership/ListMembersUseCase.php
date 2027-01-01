<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\Pagination\PageQuery;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

final class ListMembersUseCase
{
    public function __construct(private readonly OrganizationMembershipRepositoryInterface $memberships)
    {
    }

    /**
     * @return array{items: list<OrganizationMembership>, total: int}
     */
    public function paginate(UserAdministrator $actor, PageQuery $query): array
    {
        $organizationId = $actor->requireOrganization()->getId();

        return [
            'items' => $this->memberships->paginateInOrganization(
                $organizationId,
                $query->page,
                $query->perPage,
                $query->sortField,
                $query->sortDir,
            ),
            'total' => $this->memberships->countInOrganization($organizationId),
        ];
    }
}
