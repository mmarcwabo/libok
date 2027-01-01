<?php

declare(strict_types=1);

namespace Libok\Tests\Unit\Application;

use Libok\Application\Authorization\AccessResolver;
use Libok\Application\Authorization\PermissionCatalog;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;
use PHPUnit\Framework\TestCase;

final class AccessResolverTest extends TestCase
{
    public function testACustomRoleThatCannotBeReadGivesNothing(): void
    {
        $organization = $this->createStub(Organization::class);
        $organization->method('getId')->willReturn('0b7d3c0e-5f5e-4f0e-9d55-0d7f3a1c2b11');
        $role = new OrganizationRole($organization->getId(), 'Lost', MembershipRole::MANAGER, ['items.read']);
        $membership = new OrganizationMembership($organization, $this->createStub(User::class), $role);
        $roles = $this->createStub(OrganizationRoleRepositoryInterface::class);
        $roles->method('findById')->willReturn(null);
        $catalog = new PermissionCatalog(['items.read' => MembershipRole::MEMBER]);

        self::assertSame([], (new AccessResolver($catalog, $roles))->forMembership($membership)->permissions());
    }
}
