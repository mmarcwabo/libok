<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\InvitationAuthority;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;

/**
 * Sends a new link and cancels the previous one. Whoever does it answers for the invitation.
 */
final class ResendInvitationUseCase
{
    public function __construct(
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly InvitationAuthority $authority,
        private readonly InvitationMailing $mailing,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(UserAdministrator $actor, User $inviter, string $id): ?OrganizationInvitation
    {
        return $this->entityManager->getConnection()->transactional(function () use ($actor, $inviter, $id): ?OrganizationInvitation {
            $invitation = $this->invitations->findForUpdate($id);
            if ($invitation === null) {
                return null;
            }
            $this->authority->select($actor, $invitation->getRoleId() ?? $invitation->getRole());
            $invitation->askForEmail($inviter);
            $this->invitations->save($invitation);
            $this->mailing->request($invitation);

            return $invitation;
        });
    }
}
