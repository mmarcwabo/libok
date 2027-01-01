<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\InvitationAuthority;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;

/**
 * From the token to an invitation that can be accepted, in the organization it belongs to.
 * Whatever is wrong with it, the answer is null: the reason is not for the person invited.
 */
final class OpenInvitationUseCase
{
    public function __construct(
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly InvitationAuthority $authority,
        private readonly UserRepositoryInterface $users,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(string $token): ?OpenInvitation
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return null;
        }

        return $this->entityManager->getConnection()->transactional(function () use ($token): ?OpenInvitation {
            $invitation = $this->invitations->openByToken($token);
            if ($invitation === null || $invitation->isExpired()) {
                return null;
            }
            $organization = $this->entityManager->getRepository(Organization::class)->find($invitation->getOrganizationId());
            if (!$organization instanceof Organization || !$organization->isActive()) {
                return null;
            }
            $role = $this->authority->roleOf($invitation, $organization);

            return $role === null ? null : new OpenInvitation(
                $invitation,
                $organization,
                $role,
                $this->users->findByEmail($invitation->getEmail()),
            );
        });
    }
}
