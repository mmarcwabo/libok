<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides who may administer users, and in which organization. Runs after AuthMiddleware.
 *
 * - Platform administrator with X-Organization: acts in that organization.
 * - Platform administrator without it: acts on all accounts.
 * - Anyone else: needs an administering role in their current organization. Platform-wide
 *   admin/manager roles give no access here.
 */
final class UserAdministrationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantResolutionMiddleware $tenantResolution,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $user = $request->attributes->get('auth_user');
        if ($user instanceof User && $user->isPlatformAdministrator()) {
            return $this->asPlatformAdministrator($request, $next);
        }

        return $this->tenantResolution->process($request, function (Request $request) use ($next): Response {
            $membership = $request->attributes->get('tenant_membership');
            if (!$membership instanceof OrganizationMembership || !$membership->getRole()->canManageUsers()) {
                return $this->error('Forbidden.', 403, 'forbidden');
            }
            $request->attributes->set('user_administrator', UserAdministrator::member($membership));

            return $next($request);
        });
    }

    private function asPlatformAdministrator(Request $request, callable $next): Response
    {
        $hint = trim((string) $request->headers->get('X-Organization', ''));
        if ($hint === '') {
            $request->attributes->set('user_administrator', UserAdministrator::platform());

            return $next($request);
        }

        $organizations = $this->em->getRepository(Organization::class);
        $organization = $organizations->findOneBy(['id' => $hint]) ?? $organizations->findOneBy(['slug' => $hint]);
        if (!$organization instanceof Organization || !$organization->isActive()) {
            return $this->error('Organization not found.', 404, 'http.not_found');
        }

        $this->tenantResolution->enterOrganization($request, $organization);
        $request->attributes->set('user_administrator', UserAdministrator::platform($organization));

        return $next($request);
    }

    private function error(string $message, int $status, string $code): Response
    {
        return new Response(
            json_encode(['success' => false, 'message' => $message, 'code' => $code], JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']
        );
    }
}
