<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Authorization\Access;
use Libok\Application\Authorization\AccessResolver;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds out who is administering users and roles, and in which organization. Runs after
 * AuthMiddleware, and before the permission of the route is checked.
 *
 * - Platform administrator with X-Organization: acts in that organization.
 * - Platform administrator without it: acts on all accounts.
 * - Anyone else: acts with their membership of the current organization. Platform-wide
 *   admin/manager roles give nothing here.
 */
final class UserAdministrationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantResolutionMiddleware $tenantResolution,
        private readonly AccessResolver $access,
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
            $access = $request->attributes->get('access');
            if (!$membership instanceof OrganizationMembership || !$access instanceof Access) {
                return $this->error('Forbidden.', 403, 'forbidden');
            }
            $request->attributes->set('user_administrator', UserAdministrator::member($access, $membership));

            return $next($request);
        });
    }

    private function asPlatformAdministrator(Request $request, callable $next): Response
    {
        $refusal = TwoFactorPolicy::refusePlatform($request);
        if ($refusal !== null) {
            return $refusal;
        }
        $access = $this->access->forPlatformAdministrator();
        $request->attributes->set('access', $access);
        $hint = trim((string) $request->headers->get('X-Organization', ''));
        if ($hint === '') {
            $request->attributes->set('user_administrator', UserAdministrator::platform($access));

            return $next($request);
        }

        $organizations = $this->em->getRepository(Organization::class);
        $organization = mb_check_encoding($hint, 'UTF-8')
            ? $organizations->findOneBy(['id' => $hint]) ?? $organizations->findOneBy(['slug' => $hint])
            : null;
        if (!$organization instanceof Organization || !$organization->isActive()) {
            return $this->error('Organization not found.', 404, 'http.not_found');
        }

        $refusal = TwoFactorPolicy::refuseOrganization($request, $organization);
        if ($refusal !== null) {
            return $refusal;
        }

        $this->tenantResolution->enterOrganization($request, $organization);
        $request->attributes->set('user_administrator', UserAdministrator::platform($access, $organization));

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
