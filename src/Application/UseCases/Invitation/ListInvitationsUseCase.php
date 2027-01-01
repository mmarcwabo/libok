<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Libok\Application\Pagination\PageQuery;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;

final class ListInvitationsUseCase
{
    public function __construct(private readonly OrganizationInvitationRepositoryInterface $invitations)
    {
    }

    /**
     * @return array{items: list<OrganizationInvitation>, total: int}
     */
    public function paginate(PageQuery $query): array
    {
        return [
            'items' => $this->invitations->paginate($query->page, $query->perPage),
            'total' => $this->invitations->countAll(),
        ];
    }
}
