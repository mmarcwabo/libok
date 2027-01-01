<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Framework\Core\MiddlewareInterface;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts every request clean when PHP keeps running between requests: no open transaction,
 * closed entity manager, tenant, filter or loaded record is left from the one before.
 */
final class TenantResetMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly OrganizationScope $scope)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $this->scope->clear();

        return $next($request);
    }
}
