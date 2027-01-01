<?php

declare(strict_types=1);

use Libok\Framework\Controllers\Api\AuthController;
use Libok\Framework\Controllers\Api\ItemController;
use Libok\Framework\Controllers\Api\UploadController;
use Libok\Framework\Controllers\Api\UserController;
use Libok\Framework\Controllers\HealthController;
use Libok\Framework\Core\Router;

return static function (Router $router): void {
    // No transaction here: readiness must still answer when the database is down.
    $health = static function (Router $r): void {
        $r->get('/health/live', [HealthController::class, 'live']);
        $r->get('/health/ready', [HealthController::class, 'ready']);
    };

    $register = static function (Router $r): void {
        $r->post('/auth/register', [AuthController::class, 'register'], ['idempotency']);
        $r->post('/auth/login', [AuthController::class, 'login'], ['auth_ratelimit']);
        $r->post('/auth/refresh', [AuthController::class, 'refresh'], ['auth_ratelimit']);
        $r->post('/auth/logout', [AuthController::class, 'logout']);
        $r->get('/me', [AuthController::class, 'me'], ['auth']);
        $r->get('/secure/ping', [AuthController::class, 'ping'], ['auth']);

        $r->post('/uploads', [UploadController::class, 'store'], ['auth']);

        $userAdministration = ['auth', 'user_administration'];
        $r->get('/users', [UserController::class, 'index'], $userAdministration);
        $r->post('/users', [UserController::class, 'store'], $userAdministration);
        $r->get('/users/{id}', [UserController::class, 'show'], $userAdministration);
        $r->patch('/users/{id}', [UserController::class, 'update'], $userAdministration);
        $r->delete('/users/{id}', [UserController::class, 'destroy'], $userAdministration);

        $tenant = ['auth', 'tenant'];
        $r->get('/items', [ItemController::class, 'index'], $tenant);
        $r->post('/items', [ItemController::class, 'store'], [...$tenant, 'idempotency']);
        $r->get('/items/{id}', [ItemController::class, 'show'], $tenant);
        $r->patch('/items/{id}', [ItemController::class, 'update'], $tenant);
        $r->delete('/items/{id}', [ItemController::class, 'destroy'], $tenant);
    };

    // 'audit' stays inside 'transaction', so a change and its audit entry are saved together.
    // 'idempotency' goes last on a route: it needs the organization.
    $healthMiddleware = ['cors', 'security', 'json'];
    $apiMiddleware = [...$healthMiddleware, 'transaction', 'audit'];
    foreach (['/api/v1', '/api'] as $prefix) {
        $router->group($prefix, $healthMiddleware, $health);
        $router->group($prefix, $apiMiddleware, $register);
    }
};
