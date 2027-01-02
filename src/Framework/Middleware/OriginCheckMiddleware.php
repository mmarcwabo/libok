<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Framework\Core\MiddlewareInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Another website can make a browser send a change here, with the cookies of a visitor.
 * Browsers say where a request comes from: it must be this site or an allowed one
 * (CORS_ORIGIN, APP_URL, FRONTEND_URL).
 *
 * A request without cookies and without an origin, such as a webhook, goes on: it acts for
 * nobody. One without cookies but from another site is refused, because it could sign a
 * visitor in to an account they do not know.
 */
final class OriginCheckMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function process(Request $request, callable $next): Response
    {
        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        $stated = (string) $request->headers->get('Origin', '');
        $source = $stated === '' || $stated === 'null' ? (string) $request->headers->get('Referer', '') : $stated;
        $allowed = $stated === '' && $source === ''
            ? !$this->carriesSession($request)
            : $this->isAllowed($source, $request);

        return $allowed ? $next($request) : new Response(
            json_encode([
                'success' => false,
                'message' => 'This request comes from a site that is not allowed.',
                'code' => 'http.origin_refused',
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            403,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
        );
    }

    private function carriesSession(Request $request): bool
    {
        foreach (['access_token', 'refresh_token', 'two_factor', (string) session_name()] as $name) {
            if ($request->cookies->has($name)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowed(string $source, Request $request): bool
    {
        $origin = $this->originOf($source);
        if ($origin === null) {
            return false;
        }
        try {
            $host = $request->getHttpHost();
        } catch (SuspiciousOperationException) {
            return false;
        }
        $allowed = [
            ...explode(',', (string) ($_ENV['CORS_ORIGIN'] ?? '')),
            (string) ($_ENV['APP_URL'] ?? ''),
            (string) ($_ENV['FRONTEND_URL'] ?? ''),
            // This site. Behind a proxy that is not in TRUSTED_PROXIES, https looks like http here.
            $request->getScheme() . '://' . $host,
            ...($request->isSecure() ? [] : ['https://' . $host]),
        ];

        return in_array($origin, array_map($this->originOf(...), $allowed), true);
    }

    /** scheme://host[:port] in lower case, or null if this is no web address. */
    private function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!isset($parts['host']) || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $isDefault = $port === null || $port === ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($parts['host']) . ($isDefault ? '' : ':' . $port);
    }
}
