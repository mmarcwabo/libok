<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;

final class CancelInvitationUseCase
{
    public function __construct(
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(UserAdministrator $actor, string $id): bool
    {
        return $this->entityManager->getConnection()->transactional(function () use ($actor, $id): bool {
            $invitation = $this->invitations->findForUpdate($id);
            if ($invitation === null) {
                return false;
            }
            $actor->assertCanDefineRole($invitation->getRole(), []);
            $this->invitations->delete($invitation);

            return true;
        });
    }
}
