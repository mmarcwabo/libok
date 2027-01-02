<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\Authorization\Access;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;
use Libok\Framework\Controllers\BaseController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the signed-in person can see about themselves: for a switch screen and for menus.
 */
final class AccountController extends BaseController
{
    public function __construct(private readonly OrganizationMembershipRepositoryInterface $memberships)
    {
    }

    /**
     * The organizations that X-Organization accepts. Runs before one is chosen.
     */
    public function organizations(Request $request): Response
    {
        $memberships = $this->memberships->findActiveOfUser((string) $request->attributes->get('auth_user_id'));

        return $this->json(array_map(static fn (OrganizationMembership $membership): array => [
            'id' => $membership->getOrganization()->getId(),
            'slug' => $membership->getOrganization()->getSlug(),
            'name' => $membership->getOrganization()->getName(),
            'organization_role' => $membership->getRole()->value,
            'organization_role_id' => $membership->getRoleId(),
            'default' => $membership->isDefault(),
            'two_factor_required' => $membership->getOrganization()->requiresTwoFactor(),
        ], $memberships));
    }

    /**
     * To hide what would be refused. The server checks every request anyway.
     */
    public function permissions(Request $request): Response
    {
        $access = $request->attributes->get('access');
        if (!$access instanceof Access) {
            throw new \LogicException('The user_administration middleware is required.');
        }
        $organization = $request->attributes->get('tenant');

        return $this->json([
            'organization_id' => $organization instanceof Organization ? $organization->getId() : null,
            'platform_administrator' => $access->isPlatform(),
            'permissions' => $access->permissions(),
        ]);
    }
}
