<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\UseCases\Account\OwnPasswordRequiredException;
use Libok\Application\UseCases\CreateUserUseCase;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

final class AcceptInvitationUseCase
{
    public function __construct(
        private readonly OpenInvitationUseCase $open,
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly CreateUserUseCase $createUser,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Name and password are for a person who has no account yet. Nobody is signed in by it.
     *
     * @return array{OrganizationMembership, OpenInvitation}|null null if the invitation cannot be used
     */
    public function execute(string $token, ?User $signedIn, string $name, string $password): ?array
    {
        // One transaction: the invitation stays locked, so it works once.
        return $this->entityManager->getConnection()->transactional(function () use ($token, $signedIn, $name, $password): ?array {
            $open = $this->open->execute($token);
            if ($open === null) {
                return null;
            }
            if ($open->account?->getId() !== $signedIn?->getId()) {
                throw new SignInRequiredException();
            }

            $membership = $open->account === null
                ? $this->join($open, $this->createUser->execute($name, $open->invitation->getEmail(), $password, byOwner: true), true)
                : $this->joinOrReturn($open, $open->account);
            $this->memberships->save($membership);
            $this->invitations->delete($open->invitation);

            return [$membership, $open];
        });
    }

    private function join(OpenInvitation $open, User $user, bool $default): OrganizationMembership
    {
        $membership = new OrganizationMembership($open->organization, $user, $open->role);
        $membership->setDefault($default);

        return $membership;
    }

    private function joinOrReturn(OpenInvitation $open, User $user): OrganizationMembership
    {
        // Otherwise whoever chose the password could act in this organization as well.
        if (!$user->isPasswordSetByOwner()) {
            throw new OwnPasswordRequiredException();
        }
        $membership = $this->memberships->findEvenRemovedForUpdate($open->organization->getId(), $user->getId());
        if ($membership === null) {
            return $this->join($open, $user, false);
        }
        if ($membership->isActive()) {
            throw new \InvalidArgumentException('This membership already exists.');
        }
        if ($membership->getStatus() === MembershipStatus::SUSPENDED) {
            throw new \DomainException('This membership is suspended.');
        }
        $membership->setStatus(MembershipStatus::ACTIVE);
        $membership->setRole($open->role);

        return $membership;
    }
}
