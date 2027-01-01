<?php

declare(strict_types=1);

use Libok\Application\Authorization\PermissionCatalog;
use Libok\Framework\Core\Application;
use Libok\Framework\Core\MiddlewareInterface;
use Libok\Framework\Core\MiddlewareRegistry;
use Libok\Framework\Core\Router;
use Libok\Framework\Middleware\AuditMiddleware;
use Libok\Framework\Middleware\AuthMiddleware;
use Libok\Framework\Middleware\AuthRateLimitMiddleware;
use Libok\Framework\Middleware\CorsMiddleware;
use Libok\Framework\Middleware\IdempotencyMiddleware;
use Libok\Framework\Middleware\JsonBodyMiddleware;
use Libok\Framework\Middleware\OperatorMiddleware;
use Libok\Framework\Middleware\OptionalAuthMiddleware;
use Libok\Framework\Middleware\OriginCheckMiddleware;
use Libok\Framework\Middleware\PermissionMiddleware;
use Libok\Framework\Middleware\RateLimitMiddleware;
use Libok\Framework\Middleware\RequestContextMiddleware;
use Libok\Framework\Middleware\SecurityHeadersMiddleware;
use Libok\Framework\Middleware\SessionMiddleware;
use Libok\Framework\Middleware\TenantResetMiddleware;
use Libok\Framework\Middleware\TenantResolutionMiddleware;
use Libok\Framework\Middleware\TransactionMiddleware;
use Libok\Framework\Middleware\UploadRateLimitMiddleware;
use Libok\Framework\Middleware\UserAdministrationMiddleware;
use Libok\Infrastructure\Observability\RequestContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

if (!defined('LIBOK_ROOT')) {
    require_once __DIR__ . '/bootstrap.php';
}

// Only these may say for whom they ask. X-Forwarded-Host is never believed.
Request::setTrustedProxies(
    array_values(array_filter(array_map('trim', explode(',', (string) ($_ENV['TRUSTED_PROXIES'] ?? ''))))),
    Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
);

$container = require __DIR__ . '/services.php';

$middlewareRegistry = new MiddlewareRegistry($container);
$middlewareRegistry->register('request_context', RequestContextMiddleware::class);
$middlewareRegistry->register('cors', CorsMiddleware::class);
$middlewareRegistry->register('origin', OriginCheckMiddleware::class);
$middlewareRegistry->register('security', SecurityHeadersMiddleware::class);
$middlewareRegistry->register('json', JsonBodyMiddleware::class);
$middlewareRegistry->register('idempotency', IdempotencyMiddleware::class);
$middlewareRegistry->register('ratelimit', RateLimitMiddleware::class);
$middlewareRegistry->register('auth_ratelimit', AuthRateLimitMiddleware::class);
$middlewareRegistry->register('upload_ratelimit', UploadRateLimitMiddleware::class);
$middlewareRegistry->register('auth', AuthMiddleware::class);
$middlewareRegistry->register('auth_optional', OptionalAuthMiddleware::class);
$middlewareRegistry->register('operator', OperatorMiddleware::class);
$middlewareRegistry->register('transaction', TransactionMiddleware::class);
$middlewareRegistry->register('audit', AuditMiddleware::class);
$middlewareRegistry->register('tenant_reset', TenantResetMiddleware::class);
$middlewareRegistry->register('tenant', TenantResolutionMiddleware::class);
$middlewareRegistry->register('user_administration', UserAdministrationMiddleware::class);
$permissions = $container->get(PermissionCatalog::class);
$middlewareRegistry->registerFactory('permission', static fn (string $permission): MiddlewareInterface => $permissions->has($permission)
    ? new PermissionMiddleware($permission)
    : throw new LogicException("Unknown permission: {$permission}. Add it to config/permissions.php."));
$middlewareRegistry->register('session', SessionMiddleware::class);

$router = new Router($container, $middlewareRegistry);
$router->addGlobalMiddleware('request_context');
$router->addGlobalMiddleware('tenant_reset');

$registerApi = require __DIR__ . '/api_routes.php';
$registerApi($router);

$router->group('', ['origin', 'session'], static function (Router $router): void {
    $registerHtml = require __DIR__ . '/routes.php';
    $registerHtml($router);
});

$router->get('/storage/{path+}', static function (Request $req): Response {
    $path = (string) $req->attributes->get('path', '');
    $relative = ltrim(str_replace('\\', '/', $path), '/');
    $firstSegment = explode('/', $relative)[0] ?? '';
    $allowedDirs = ['avatars', 'uploads'];

    if ($relative === '' || str_contains($relative, "\0") || !in_array($firstSegment, $allowedDirs, true)) {
        return new Response('Forbidden.', 403);
    }

    $roots = [];
    foreach ([
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'storage',
        (string) ($_ENV['PUBLIC_STORAGE_PATH'] ?? ''),
        (string) ($_ENV['STORAGE_PATH'] ?? LIBOK_STORAGE),
    ] as $root) {
        $root = rtrim($root, '/\\');
        if ($root === '') {
            continue;
        }
        $resolvedRoot = realpath($root);
        if ($resolvedRoot !== false) {
            $roots[] = $resolvedRoot;
        }
    }

    $realFile = false;
    foreach ($roots as $root) {
        $candidate = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $resolved = realpath($candidate);
        $prefix = $root . DIRECTORY_SEPARATOR;
        if ($resolved !== false && is_file($resolved) && str_starts_with($resolved, $prefix)) {
            $realFile = $resolved;
            break;
        }
    }

    if ($realFile === false) {
        return new Response('Not found.', 404);
    }

    $ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
    $mimeByExt = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];
    $detected = mime_content_type($realFile) ?: null;
    $mime = $mimeByExt[$ext] ?? $detected ?? 'application/octet-stream';
    $response = new BinaryFileResponse($realFile, 200, [
        'Content-Type' => $mime,
        'Cache-Control' => 'public, max-age=86400',
        'X-Content-Type-Options' => 'nosniff',
    ]);
    $response->setContentDisposition('inline', basename($realFile));

    return $response;
}, ['cors']);

return new Application(
    $router,
    $container->get(LoggerInterface::class),
    $container->get(RequestContext::class),
);
