<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\UseCases\CreateUserUseCase;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Creates an account and its membership of the current organization together.
 */
final class CreateMemberUseCase
{
    public function __construct(
        private readonly CreateUserUseCase $createUser,
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<string> $platformRoles
     */
    public function execute(
        UserAdministrator $actor,
        string $name,
        string $email,
        string $password,
        MembershipRole $role = MembershipRole::MEMBER,
        array $platformRoles = [User::ROLE_MEMBER],
    ): OrganizationMembership {
        $actor->assertCanGrantPlatformRoles($platformRoles);
        $actor->assertCanGrant($role);

        // Not wrapInTransaction(): it closes the entity manager on a plain validation
        // error, which would break the next request of a long-running process.
        $this->entityManager->beginTransaction();
        try {
            $user = $this->createUser->execute($name, $email, $password, $platformRoles);
            $membership = new OrganizationMembership($actor->requireOrganization(), $user, $role);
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
