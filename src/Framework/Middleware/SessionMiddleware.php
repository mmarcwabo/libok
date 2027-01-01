<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class SessionMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $next): Response
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // What php.ini asks for is never weakened. In production the API cookies are Secure as well.
            $ini = ini_get_all('session') ?: [];
            session_start([
                'use_strict_mode' => true,
                'cookie_httponly' => true,
                'cookie_samesite' => strcasecmp((string) ($ini['session.cookie_samesite']['global_value'] ?? ''), 'Strict') === 0 ? 'Strict' : 'Lax',
                'cookie_secure' => $request->isSecure()
                    || ($_ENV['APP_ENV'] ?? 'production') === 'production'
                    || filter_var($ini['session.cookie_secure']['global_value'] ?? '', FILTER_VALIDATE_BOOL),
            ]);
        }

        return $next($request);
    }
}
