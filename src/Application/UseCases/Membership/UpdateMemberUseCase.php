<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\RoleSelector;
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
        private readonly RoleSelector $roles,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Null arguments keep the current value.
     *
     * @param string|MembershipRole|null $role the id of a custom role, or a built-in role
     */
    public function execute(
        UserAdministrator $actor,
        string $userId,
        ?string $name,
        ?string $email,
        string|MembershipRole|null $role,
    ): ?OrganizationMembership {
        // Everything below is checked on locked rows: without that, a change made at the
        // same moment by someone of higher rank would be overwritten.
        $this->entityManager->beginTransaction();
        try {
            $membership = $this->apply($actor, $userId, $name, $email, $role);
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $membership;
    }

    private function apply(
        UserAdministrator $actor,
        string $userId,
        ?string $name,
        ?string $email,
        string|MembershipRole|null $role,
    ): ?OrganizationMembership {
        $organizationId = $actor->requireOrganization()->getId();
        $membership = $this->memberships->findInOrganizationForUpdate($organizationId, $userId);
        if ($membership === null) {
            return null;
        }

        $actor->assertCanManage($membership);
        $newRole = null;
        if ($role !== null) {
            $actor->assertCanChooseRoles();
            $newRole = $this->roles->select($actor, $role);
        }

        $user = $membership->getUser();
        $name ??= $user->getName();
        $email ??= $user->getEmail();
        if (trim($name) !== $user->getName() || strtolower(trim($email)) !== $user->getEmail()) {
            $actor->assertCanEditAccount(
                $user,
                $this->memberships->belongsToAnotherOrganization($userId, $organizationId),
            );
            $this->updateUser->execute($userId, $name, $email);
        }
        if ($newRole !== null) {
            $membership->setRole($newRole);
            $this->memberships->save($membership);
        }

        return $membership;
    }
}
