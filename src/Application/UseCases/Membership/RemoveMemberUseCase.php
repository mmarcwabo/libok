<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Membership;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Ends a membership. The person's account is kept.
 */
final class RemoveMemberUseCase
{
    public function __construct(
        private readonly OrganizationMembershipRepositoryInterface $memberships,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(UserAdministrator $actor, string $userId): bool
    {
        $this->entityManager->beginTransaction();
        try {
            $membership = $this->memberships->findInOrganizationForUpdate($actor->requireOrganization()->getId(), $userId);
            if ($membership !== null) {
                $actor->assertCanManage($membership);
                $membership->setStatus(MembershipStatus::REMOVED);
                $membership->setDefault(false);
                if ($membership->getRoleId() !== null) {
                    // Lets the organization delete the role. The level alone must not become
                    // a built-in role if the membership is ever resumed.
                    $membership->setRole(MembershipRole::MEMBER);
                }
                $this->memberships->save($membership);
            }
            $this->entityManager->commit();
        } catch (\Throwable $error) {
            $this->entityManager->rollback();
            throw $error;
        }

        return $membership !== null;
    }
}
