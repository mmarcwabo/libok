<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\InvitationAuthority;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

final class CreateInvitationUseCase
{
    public function __construct(
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly InvitationAuthority $authority,
        private readonly InvitationMailing $mailing,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Says nothing about accounts outside the organization.
     *
     * @param string|MembershipRole|null $role the id of a custom role, a built-in role, or null for member
     */
    public function execute(
        UserAdministrator $actor,
        User $inviter,
        string $email,
        string|MembershipRole|null $role,
    ): OrganizationInvitation {
        return $this->entityManager->getConnection()->transactional(function () use ($actor, $inviter, $email, $role): OrganizationInvitation {
            $organizationId = $actor->requireOrganization()->getId();
            $invitation = new OrganizationInvitation(
                $organizationId,
                $email,
                $this->authority->select($actor, $role ?? MembershipRole::MEMBER),
                $inviter,
            );
            if ($this->memberships->findInOrganizationByEmail($organizationId, $invitation->getEmail()) !== null) {
                throw new \InvalidArgumentException('A member with this email already exists.');
            }
            $this->invitations->save($invitation);
            $this->mailing->request($invitation);

            return $invitation;
        });
    }
}
