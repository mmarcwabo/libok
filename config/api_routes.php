<?php

declare(strict_types=1);

use Libok\Framework\Controllers\Api\AccountController;
use Libok\Framework\Controllers\Api\AccountSecurityController;
use Libok\Framework\Controllers\Api\AuthController;
use Libok\Framework\Controllers\Api\InvitationController;
use Libok\Framework\Controllers\Api\ItemController;
use Libok\Framework\Controllers\Api\OrganizationController;
use Libok\Framework\Controllers\Api\RoleController;
use Libok\Framework\Controllers\Api\TwoFactorController;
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
        $r->post('/auth/register', [AuthController::class, 'register'], ['ratelimit', 'idempotency']);
        $r->post('/auth/login', [AuthController::class, 'login'], ['auth_ratelimit']);
        $r->post('/auth/two-factor', [AuthController::class, 'twoFactor'], ['auth_ratelimit']);
        $r->post('/auth/refresh', [AuthController::class, 'refresh'], ['auth_ratelimit']);
        $r->post('/auth/logout', [AuthController::class, 'logout']);
        // For someone who cannot sign in: the link sent by email is the permission.
        $r->post('/auth/password/forgot', [AccountSecurityController::class, 'forgotPassword'], ['ratelimit']);
        $r->post('/auth/password/reset', [AccountSecurityController::class, 'resetPassword'], ['ratelimit']);
        $r->post('/auth/email/resend', [AccountSecurityController::class, 'resendConfirmation'], ['ratelimit']);
        $r->post('/auth/email/confirm', [AccountSecurityController::class, 'confirmEmail'], ['ratelimit']);
        $r->get('/me', [AuthController::class, 'me'], ['auth']);
        $r->get('/secure/ping', [AuthController::class, 'ping'], ['auth']);

        $r->post('/me/password', [AccountSecurityController::class, 'changePassword'], ['ratelimit', 'auth']);
        $r->post('/me/email', [AccountSecurityController::class, 'changeEmail'], ['ratelimit', 'auth']);
        $r->post('/me/email/confirm', [AccountSecurityController::class, 'confirmNewEmail'], ['ratelimit', 'auth']);
        $r->get('/me/sessions', [AccountSecurityController::class, 'sessions'], ['auth']);
        $r->delete('/me/sessions', [AccountSecurityController::class, 'endOtherSessions'], ['auth']);
        $r->delete('/me/sessions/{id}', [AccountSecurityController::class, 'endSession'], ['auth']);

        $r->get('/me/two-factor', [TwoFactorController::class, 'show'], ['auth']);
        $r->post('/me/two-factor/start', [TwoFactorController::class, 'start'], ['ratelimit', 'auth']);
        $r->post('/me/two-factor/confirm', [TwoFactorController::class, 'confirm'], ['ratelimit', 'auth']);
        $r->post('/me/two-factor/off', [TwoFactorController::class, 'turnOff'], ['ratelimit', 'auth']);
        $r->post('/me/two-factor/recovery-codes', [TwoFactorController::class, 'renewRecoveryCodes'], ['ratelimit', 'auth']);

        $r->get('/me/organizations', [AccountController::class, 'organizations'], ['auth']);

        // Every route below declares its permission. RoutePermissionTest lists the exceptions.
        $userAdministration = ['auth', 'user_administration'];
        $r->get('/me/permissions', [AccountController::class, 'permissions'], $userAdministration);
        $r->get('/users', [UserController::class, 'index'], [...$userAdministration, 'permission:users.read']);
        $r->post('/users', [UserController::class, 'store'], [...$userAdministration, 'permission:users.create']);
        $r->get('/users/{id}', [UserController::class, 'show'], [...$userAdministration, 'permission:users.read']);
        $r->patch('/users/{id}', [UserController::class, 'update'], [...$userAdministration, 'permission:users.update']);
        $r->delete('/users/{id}', [UserController::class, 'destroy'], [...$userAdministration, 'permission:users.remove']);

        $r->get('/permissions', [RoleController::class, 'permissions'], [...$userAdministration, 'permission:roles.read']);
        $r->get('/roles', [RoleController::class, 'index'], [...$userAdministration, 'permission:roles.read']);
        $r->post('/roles', [RoleController::class, 'store'], [...$userAdministration, 'permission:roles.manage']);
        $r->get('/roles/{id}', [RoleController::class, 'show'], [...$userAdministration, 'permission:roles.read']);
        $r->patch('/roles/{id}', [RoleController::class, 'update'], [...$userAdministration, 'permission:roles.manage']);
        $r->delete('/roles/{id}', [RoleController::class, 'destroy'], [...$userAdministration, 'permission:roles.manage']);

        $r->get('/invitations', [InvitationController::class, 'index'], [...$userAdministration, 'permission:users.invite']);
        $r->post('/invitations', [InvitationController::class, 'store'], [...$userAdministration, 'permission:users.invite']);
        $r->post('/invitations/{id}/resend', [InvitationController::class, 'resend'], [...$userAdministration, 'permission:users.invite']);
        $r->delete('/invitations/{id}', [InvitationController::class, 'destroy'], [...$userAdministration, 'permission:users.invite']);
        // For the person invited: the token is the permission.
        $r->post('/invitations/lookup', [InvitationController::class, 'lookup'], ['ratelimit']);
        $r->post('/invitations/accept', [InvitationController::class, 'accept'], ['ratelimit', 'auth_optional']);

        $tenant = ['auth', 'tenant'];
        $r->get('/organization/security', [OrganizationController::class, 'security'], [...$tenant, 'permission:organization.security']);
        $r->patch('/organization/security', [OrganizationController::class, 'updateSecurity'], [...$tenant, 'permission:organization.security']);

        $r->post('/uploads', [UploadController::class, 'store'], [...$tenant, 'permission:files.upload', 'upload_ratelimit']);

        $r->get('/items', [ItemController::class, 'index'], [...$tenant, 'permission:items.read']);
        $r->post('/items', [ItemController::class, 'store'], [...$tenant, 'permission:items.create', 'idempotency']);
        $r->get('/items/{id}', [ItemController::class, 'show'], [...$tenant, 'permission:items.read']);
        $r->patch('/items/{id}', [ItemController::class, 'update'], [...$tenant, 'permission:items.update']);
        $r->delete('/items/{id}', [ItemController::class, 'destroy'], [...$tenant, 'permission:items.delete']);
    };

    // 'audit' stays inside 'transaction', so a change and its audit entry are saved together.
    // 'idempotency' goes last on a route: it needs the organization.
    $healthMiddleware = ['cors', 'security', 'json'];
    $apiMiddleware = [...$healthMiddleware, 'origin', 'transaction', 'audit'];
    foreach (['/api/v1', '/api'] as $prefix) {
        $router->group($prefix, $healthMiddleware, $health);
        $router->group($prefix, $apiMiddleware, $register);
    }
};
