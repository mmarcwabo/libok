<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\UseCases\UpdateUserUseCase;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

final class UpdateMemberUseCase
{
    public function __construct(
        private readonly UpdateUserUseCase $updateUser,
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Null arguments keep the current value.
     */
    public function execute(
        UserAdministrator $actor,
        string $userId,
        ?string $name,
        ?string $email,
        ?MembershipRole $role,
    ): ?OrganizationMembership {
        $organizationId = $actor->requireOrganization()->getId();
        $membership = $this->memberships->findInOrganization($organizationId, $userId);
        if ($membership === null) {
            return null;
        }

        $actor->assertCanManage($membership);
        if ($role !== null) {
            $actor->assertCanGrant($role);
        }

        $user = $membership->getUser();
        $name ??= $user->getName();
        $email ??= $user->getEmail();
        $accountChanges = trim($name) !== $user->getName() || strtolower(trim($email)) !== $user->getEmail();
        if ($accountChanges) {
            $actor->assertCanEditAccount(
                $user,
                $this->memberships->belongsToAnotherOrganization($userId, $organizationId),
            );
        }

        $this->entityManager->beginTransaction();
        try {
            if ($accountChanges) {
                $this->updateUser->execute($userId, $name, $email);
            }
            if ($role !== null && $role !== $membership->getRole()) {
                $membership->setRole($role);
                $this->memberships->save($membership);
            }
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $membership;
    }
}
