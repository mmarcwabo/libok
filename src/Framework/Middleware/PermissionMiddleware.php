<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Application\Authorization\Access;
use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Written "permission:items.read" on a route. Runs after 'tenant' or 'user_administration',
 * which find out what the caller may do. Without them it refuses everything.
 */
final class PermissionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $permission)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $access = $request->attributes->get('access');
        if ($access instanceof Access && $access->allows($this->permission)) {
            return $next($request);
        }

        return new Response(
            json_encode(['success' => false, 'message' => 'Forbidden.', 'code' => 'forbidden'], JSON_UNESCAPED_SLASHES),
            403,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']
        );
    }
}
