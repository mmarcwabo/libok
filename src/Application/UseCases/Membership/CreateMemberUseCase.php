<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\RoleSelector;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\UseCases\CreateUserUseCase;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Creates an account and its membership of the current organization together.
 */
final class CreateMemberUseCase
{
    public function __construct(
        private readonly CreateUserUseCase $createUser,
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly RoleSelector $roles,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string|MembershipRole|null $role the id of a custom role, a built-in role, or null for member
     * @param list<string> $platformRoles
     */
    public function execute(
        UserAdministrator $actor,
        string $name,
        string $email,
        string $password,
        string|MembershipRole|null $role = null,
        array $platformRoles = [User::ROLE_MEMBER],
    ): OrganizationMembership {
        $actor->assertCanGrantPlatformRoles($platformRoles);
        if ($role !== null) {
            $actor->assertCanChooseRoles();
        }

        // Not wrapInTransaction(): it closes the entity manager on a plain validation
        // error, which would break the next request of a long-running process.
        $this->entityManager->beginTransaction();
        try {
            $selected = $this->roles->select($actor, $role ?? MembershipRole::MEMBER);
            $this->invitations->deleteByEmail($email);
            $user = $this->createUser->execute($name, $email, $password, $platformRoles);
            $membership = new OrganizationMembership($actor->requireOrganization(), $user, $selected);
            $membership->setDefault(true);
            $this->memberships->save($membership);
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $membership;
    }
}
