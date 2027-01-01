<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For a public route that behaves differently for someone signed in. Without an access
 * cookie the request goes on with nobody; a wrong one is refused as usual.
 */
final class OptionalAuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly AuthMiddleware $auth)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        return (string) $request->cookies->get('access_token', '') === ''
            ? $next($request)
            : $this->auth->process($request, $next);
    }
}
