<?php

declare(strict_types=1);

namespace Tests\Framework;

use Libok\Application\Authorization\PermissionCatalog;

/**
 * Every route checks a permission, or is listed here with the reason.
 */
final class RoutePermissionTest extends KernelTestCase
{
    /** Anyone, signed in or not. */
    private const PUBLIC = [
        'GET /health/live', 'GET /health/ready',
        'POST /auth/register', 'POST /auth/login', 'POST /auth/two-factor', 'POST /auth/refresh', 'POST /auth/logout',
        'POST /auth/password/forgot', 'POST /auth/password/reset', 'POST /auth/email/resend', 'POST /auth/email/confirm',
        // With the token from the email, and a rate limit.
        'POST /invitations/lookup', 'POST /invitations/accept',
    ];

    /** Signed in: shows the caller only what belongs to them. */
    private const OWN_ACCOUNT = [
        'GET /me', 'GET /me/organizations', 'GET /me/permissions', 'GET /secure/ping',
        'POST /me/password', 'POST /me/email', 'POST /me/email/confirm',
        'GET /me/two-factor', 'POST /me/two-factor/start', 'POST /me/two-factor/confirm', 'POST /me/two-factor/off', 'POST /me/two-factor/recovery-codes',
        'GET /me/sessions', 'DELETE /me/sessions', 'DELETE /me/sessions/{id}',
    ];

    /** The HTML demo: sign-in, and screens that UserController keeps for platform administrators. */
    private const HTML = [
        'GET /', 'GET /login', 'POST /login', 'POST /login/two-factor', 'GET /register', 'POST /register', 'GET /logout',
        'GET /users', 'GET /users/create', 'POST /users', 'GET /users/edit', 'POST /users/update', 'POST /users/delete',
        // Public files, by design of the kernel.
        'GET /storage/{path+}',
    ];

    /** A wrong permission is as bad as none, so each one is written twice. */
    private const PERMISSIONS = [
        'GET /users' => 'users.read', 'POST /users' => 'users.create', 'GET /users/{id}' => 'users.read',
        'PATCH /users/{id}' => 'users.update', 'DELETE /users/{id}' => 'users.remove',
        'GET /invitations' => 'users.invite', 'POST /invitations' => 'users.invite',
        'POST /invitations/{id}/resend' => 'users.invite', 'DELETE /invitations/{id}' => 'users.invite',
        'GET /permissions' => 'roles.read', 'GET /roles' => 'roles.read', 'POST /roles' => 'roles.manage',
        'GET /roles/{id}' => 'roles.read', 'PATCH /roles/{id}' => 'roles.manage', 'DELETE /roles/{id}' => 'roles.manage',
        'GET /organization/security' => 'organization.security', 'PATCH /organization/security' => 'organization.security',
        'POST /uploads' => 'files.upload',
        'GET /items' => 'items.read', 'POST /items' => 'items.create', 'GET /items/{id}' => 'items.read',
        'PATCH /items/{id}' => 'items.update', 'DELETE /items/{id}' => 'items.delete',
    ];

    public function testEveryRouteDeclaresAPermissionOrIsReviewed(): void
    {
        $this->bootApplication();
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        // config/app.php leaves its router in this scope.
        require dirname(__DIR__, 2) . '/config/app.php';
        /** @var \Libok\Framework\Core\Router $router */
        $withoutPermission = [];
        $used = [];
        $signedIn = [];
        foreach ($router->routes() as $route) {
            $name = $route['method'] . ' ' . $route['pattern'];
            $permissions = array_values(array_filter($route['middleware'], static fn (string $m): bool => str_starts_with($m, 'permission:')));
            if ($permissions === []) {
                $withoutPermission[] = $name;
                if (in_array('auth', $route['middleware'], true)) {
                    $signedIn[] = $name;
                }
                continue;
            }
            self::assertCount(1, $permissions, $name);
            $used[$name] = substr($permissions[0], strlen('permission:'));
            $position = array_flip($route['middleware']);
            self::assertLessThan($position[$permissions[0]], $position['auth'] ?? 99, $name);
            self::assertLessThan($position[$permissions[0]], $position['tenant'] ?? $position['user_administration'] ?? 99, $name);
            self::assertGreaterThan($position[$permissions[0]], $position['idempotency'] ?? 99, $name . ' could replay an answer without the permission.');
        }

        $reviewed = self::HTML;
        $ownAccount = [];
        $expected = [];
        foreach (['/api', '/api/v1'] as $prefix) {
            foreach ([...self::PUBLIC, ...self::OWN_ACCOUNT] as $route) {
                $reviewed[] = str_replace(' /', ' ' . $prefix . '/', $route);
            }
            foreach (self::OWN_ACCOUNT as $route) {
                $ownAccount[] = str_replace(' /', ' ' . $prefix . '/', $route);
            }
            foreach (self::PERMISSIONS as $route => $permission) {
                $expected[str_replace(' /', ' ' . $prefix . '/', $route)] = $permission;
            }
        }
        self::assertEqualsCanonicalizing($reviewed, $withoutPermission);
        self::assertEqualsCanonicalizing($ownAccount, $signedIn);
        self::assertEquals($expected, $used);
        // roles.assign is checked inside PATCH and POST /users, when a role is chosen.
        self::assertEqualsCanonicalizing(
            array_diff($container->get(PermissionCatalog::class)->all(), ['roles.assign']),
            array_values(array_unique($used)),
        );
    }

    public function testAnUnknownPermissionStopsTheStart(): void
    {
        $this->bootApplication();
        require dirname(__DIR__, 2) . '/config/app.php';
        /** @var \Libok\Framework\Core\Router $router */
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unknown permission: items.raed');
        $router->get('/typo', static fn (): null => null, ['permission:items.raed']);
    }
}
