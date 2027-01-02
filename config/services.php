<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Libok\Application\Authorization\AccessResolver;
use Libok\Application\Authorization\InvitationAuthority;
use Libok\Application\Authorization\PermissionCatalog;
use Libok\Application\Authorization\RoleSelector;
use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Application\Contracts\CacheStoreInterface;
use Libok\Application\Contracts\InvitationMailerInterface;
use Libok\Application\Contracts\JobQueueInterface;
use Libok\Application\Contracts\MailerInterface;
use Libok\Application\Contracts\MalwareScannerInterface;
use Libok\Application\Contracts\ObjectStorageInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Application\Contracts\RateLimiterInterface;
use Libok\Application\UseCases\Account\ChangeEmailUseCase;
use Libok\Application\UseCases\Account\ChangePasswordUseCase;
use Libok\Application\UseCases\Account\ConfirmEmailUseCase;
use Libok\Application\UseCases\Account\CurrentPassword;
use Libok\Application\UseCases\Account\RequestAccountLinkUseCase;
use Libok\Application\UseCases\Account\ResetPasswordUseCase;
use Libok\Application\UseCases\Account\SendAccountLinkUseCase;
use Libok\Application\UseCases\Auth\LoginUseCase;
use Libok\Application\UseCases\Auth\LogoutUseCase;
use Libok\Application\UseCases\Auth\RefreshTokenUseCase;
use Libok\Application\UseCases\Auth\SessionService;
use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Application\UseCases\CreateItemUseCase;
use Libok\Application\UseCases\CreateUserUseCase;
use Libok\Application\UseCases\DeleteItemUseCase;
use Libok\Application\UseCases\DeleteUserUseCase;
use Libok\Application\UseCases\FindItemUseCase;
use Libok\Application\UseCases\FindUserUseCase;
use Libok\Application\UseCases\Invitation\AcceptInvitationUseCase;
use Libok\Application\UseCases\Invitation\CancelInvitationUseCase;
use Libok\Application\UseCases\Invitation\CreateInvitationUseCase;
use Libok\Application\UseCases\Invitation\InvitationMailing;
use Libok\Application\UseCases\Invitation\ListInvitationsUseCase;
use Libok\Application\UseCases\Invitation\OpenInvitationUseCase;
use Libok\Application\UseCases\Invitation\ResendInvitationUseCase;
use Libok\Application\UseCases\Invitation\SendInvitationUseCase;
use Libok\Application\UseCases\ListItemsUseCase;
use Libok\Application\UseCases\ListUsersUseCase;
use Libok\Application\UseCases\LoginUserUseCase;
use Libok\Application\UseCases\Membership\CreateMemberUseCase;
use Libok\Application\UseCases\Membership\FindMemberUseCase;
use Libok\Application\UseCases\Membership\ListMembersUseCase;
use Libok\Application\UseCases\Membership\RemoveMemberUseCase;
use Libok\Application\UseCases\Membership\UpdateMemberUseCase;
use Libok\Application\UseCases\RegisterUserUseCase;
use Libok\Application\UseCases\Role\CreateRoleUseCase;
use Libok\Application\UseCases\Role\DeleteRoleUseCase;
use Libok\Application\UseCases\Role\FindRoleUseCase;
use Libok\Application\UseCases\Role\ListRolesUseCase;
use Libok\Application\UseCases\Role\UpdateRoleUseCase;
use Libok\Application\UseCases\TwoFactor\ReencryptSecretsUseCase;
use Libok\Application\UseCases\TwoFactor\ResetTwoFactorUseCase;
use Libok\Application\UseCases\TwoFactor\SetUpTwoFactorUseCase;
use Libok\Application\UseCases\TwoFactor\TwoFactorCheck;
use Libok\Application\UseCases\TwoFactor\TwoFactorSignIn;
use Libok\Application\UseCases\UpdateItemUseCase;
use Libok\Application\UseCases\UpdateUserUseCase;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\AuditLogRepositoryInterface;
use Libok\Domain\Repositories\ItemRepositoryInterface;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;
use Libok\Domain\Repositories\RefreshTokenRepositoryInterface;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Framework\Controllers\Api\AccountController;
use Libok\Framework\Controllers\Api\AccountSecurityController;
use Libok\Framework\Controllers\Api\AuthController as ApiAuthController;
use Libok\Framework\Controllers\Api\InvitationController;
use Libok\Framework\Controllers\Api\ItemController;
use Libok\Framework\Controllers\Api\OrganizationController;
use Libok\Framework\Controllers\Api\RoleController;
use Libok\Framework\Controllers\Api\TwoFactorController;
use Libok\Framework\Controllers\Api\UploadController;
use Libok\Framework\Controllers\Api\UserController as ApiUserController;
use Libok\Framework\Controllers\AuthController;
use Libok\Framework\Controllers\HealthController;
use Libok\Framework\Controllers\UserController;
use Libok\Framework\Middleware\AuditMiddleware;
use Libok\Framework\Middleware\AuthRateLimitMiddleware;
use Libok\Framework\Middleware\IdempotencyMiddleware;
use Libok\Framework\Middleware\OperatorMiddleware;
use Libok\Framework\Middleware\RateLimitMiddleware;
use Libok\Framework\Middleware\TenantResetMiddleware;
use Libok\Framework\Middleware\TenantResolutionMiddleware;
use Libok\Framework\Middleware\TransactionMiddleware;
use Libok\Framework\Middleware\UploadRateLimitMiddleware;
use Libok\Framework\Middleware\UserAdministrationMiddleware;
use Libok\Infrastructure\Cache\FilesystemCacheStore;
use Libok\Infrastructure\Cache\FixedWindowRateLimiter;
use Libok\Infrastructure\Mail\AccountMailer;
use Libok\Infrastructure\Mail\InvitationMailer;
use Libok\Infrastructure\Mail\MailerService;
use Libok\Infrastructure\Mail\NullMailer;
use Libok\Infrastructure\Observability\ContextSanitizer;
use Libok\Infrastructure\Observability\JsonLogger;
use Libok\Infrastructure\Observability\RequestContext;
use Libok\Infrastructure\Persistence\DoctrineOutboxWriter;
use Libok\Infrastructure\Persistence\Filters\TenantFilter;
use Libok\Infrastructure\Persistence\Listeners\TenantAssignmentSubscriber;
use Libok\Infrastructure\Persistence\Listeners\TenantReferenceSchemaSubscriber;
use Libok\Infrastructure\Persistence\MappingFingerprint;
use Libok\Infrastructure\Persistence\ReopeningEntityManager;
use Libok\Infrastructure\Persistence\Repositories\DoctrineAccountTokenRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineAuditLogRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineItemRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineOrganizationInvitationRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineOrganizationMembershipRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineOrganizationRoleRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineRefreshTokenRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineTwoFactorRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineUserRepository;
use Libok\Infrastructure\Persistence\Repositories\DoctrineUserSessionRepository;
use Libok\Infrastructure\Persistence\TenantConnection;
use Libok\Infrastructure\Queue\EmailJobHandler;
use Libok\Infrastructure\Queue\FilesystemJobQueue;
use Libok\Infrastructure\Queue\JobWorker;
use Libok\Infrastructure\Queue\KernelWorker;
use Libok\Infrastructure\Queue\OutboxPublisher;
use Libok\Infrastructure\Services\AuditLogService;
use Libok\Infrastructure\Services\FileStorageService;
use Libok\Infrastructure\Services\JwtService;
use Libok\Infrastructure\Services\PasswordService;
use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\TotpService;
use Libok\Infrastructure\Storage\LocalPrivateStorage;
use Libok\Infrastructure\Storage\NullMalwareScanner;
use Libok\Infrastructure\Storage\S3CompatibleStorage;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Libok\Infrastructure\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

if (!function_exists('isMemorySqlite')) {
    function isMemorySqlite(): bool
    {
        $driver = (string) ($_ENV['DB_DRIVER'] ?? 'pdo_pgsql');
        $sqlitePath = (string) ($_ENV['DB_PATH'] ?? ':memory:');

        return $driver === 'pdo_sqlite' && ($sqlitePath === ':memory:' || $sqlitePath === '');
    }
}

if (!function_exists('sharedTenantContext')) {
    function sharedTenantContext(): TenantContext
    {
        static $context = null;
        if (!isMemorySqlite()) {
            return new TenantContext();
        }
        if (!$context instanceof TenantContext) {
            $context = new TenantContext();
        }

        return $context;
    }
}

if (!function_exists('buildEntityManager')) {
    /**
     * @param array{user: string, password: string}|null $credentials Defaults to DB_USER and DB_PASSWORD.
     */
    function buildEntityManager(?TenantContext $tenantContext = null, ?array $credentials = null): ReopeningEntityManager
    {
        static $memoryEm = null;
        static $mapping = null;
        $tenantContext ??= sharedTenantContext();

        $metadataDriver = new AttributeDriver([LIBOK_SRC . '/Domain/Entities']);
        // Classes cannot change within a process: once is enough.
        $mapping ??= MappingFingerprint::of($metadataDriver, [TenantFilter::class]);
        $isTest = strtolower((string) ($_ENV['APP_ENV'] ?? '')) === 'test';
        $isDevMode = $isTest || filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $proxyDir = LIBOK_STORAGE . '/cache/proxies/' . $mapping;
        if (!is_dir($proxyDir) && !mkdir($proxyDir, 0750, true) && !is_dir($proxyDir)) {
            throw new RuntimeException('Unable to create Doctrine proxy directory.');
        }

        if ($isDevMode) {
            $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
        } else {
            $metaCacheDir = LIBOK_STORAGE . '/cache/doctrine';
            if (!is_dir($metaCacheDir) && !mkdir($metaCacheDir, 0750, true) && !is_dir($metaCacheDir)) {
                throw new RuntimeException('Unable to create Doctrine metadata cache directory.');
            }
            $cache = new Symfony\Component\Cache\Adapter\PhpFilesAdapter(
                // The database type decides how ids are generated.
                namespace: $mapping . '_' . ($_ENV['DB_DRIVER'] ?? 'pdo_pgsql'),
                directory: $metaCacheDir,
            );
        }

        $config = ORMSetup::createConfiguration(
            isDevMode: $isDevMode,
            proxyDir: $proxyDir,
            cache: $cache,
        );
        $config->setMetadataDriverImpl($metadataDriver);
        $config->setAutoGenerateProxyClasses(Doctrine\ORM\Proxy\ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS);
        $config->addFilter('tenant', TenantFilter::class);

        $driver = (string) ($_ENV['DB_DRIVER'] ?? 'pdo_pgsql');
        $sqlitePath = (string) ($_ENV['DB_PATH'] ?? ':memory:');
        $useMemorySqlite = isMemorySqlite();

        if ($useMemorySqlite && $memoryEm instanceof ReopeningEntityManager) {
            $memoryEm->reopenIfClosed();

            return $memoryEm;
        }

        if ($driver === 'pdo_sqlite') {
            $connectionParams = $useMemorySqlite
                ? ['driver' => 'pdo_sqlite', 'memory' => true]
                : ['driver' => 'pdo_sqlite', 'path' => $sqlitePath];
        } else {
            $env = static function (string $key): string {
                $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
                if (!is_string($value) || $value === '') {
                    throw new RuntimeException("Missing required environment variable: {$key}");
                }

                return $value;
            };
            $connectionParams = [
                'driver' => $driver,
                'host' => $env('DB_HOST'),
                'port' => (int) $env('DB_PORT'),
                'dbname' => $env('DB_NAME'),
                'user' => $credentials['user'] ?? $env('DB_USER'),
                'password' => $credentials['password'] ?? $env('DB_PASSWORD'),
                'charset' => $driver === 'pdo_mysql' ? 'utf8mb4' : 'utf8',
            ];
        }

        $eventManager = new EventManager();
        $eventManager->addEventSubscriber(new TenantAssignmentSubscriber($tenantContext));
        $references = new TenantReferenceSchemaSubscriber();
        $eventManager->addEventSubscriber($references);
        $connection = DriverManager::getConnection(
            $connectionParams + ['wrapperClass' => TenantConnection::class],
            $config,
            $eventManager,
        );
        $connection->bindTenantContext($tenantContext);
        $entityManager = new ReopeningEntityManager(new EntityManager($connection, $config, $eventManager));
        $references->bind($entityManager);

        if ($useMemorySqlite) {
            $memoryEm = $entityManager;
        }

        return $entityManager;
    }
}

if (!function_exists('buildMigrationEntityManager')) {
    /**
     * For the command line only. On PostgreSQL, migrations use a role of their own.
     */
    function buildMigrationEntityManager(): EntityManagerInterface
    {
        $credentials = null;
        if (($_ENV['DB_DRIVER'] ?? 'pdo_pgsql') === 'pdo_pgsql') {
            $user = (string) ($_ENV['DB_MIGRATION_USER'] ?? '');
            if ($user === '') {
                throw new RuntimeException('DB_MIGRATION_USER is required on PostgreSQL. See "Database roles" in README.md.');
            }
            $credentials = ['user' => $user, 'password' => (string) ($_ENV['DB_MIGRATION_PASSWORD'] ?? '')];
        }

        return buildEntityManager(new TenantContext(), $credentials);
    }
}

$containerBuilder = new ContainerBuilder();
$containerBuilder->addDefinitions([
    TenantContext::class => DI\factory(static fn (): TenantContext => sharedTenantContext()),
    EntityManagerInterface::class => DI\factory(
        static fn (TenantContext $tenantContext): EntityManagerInterface => buildEntityManager($tenantContext)
    ),
    Connection::class => DI\factory(
        static fn (EntityManagerInterface $entityManager): Connection => $entityManager->getConnection()
    ),
    RequestContext::class => DI\autowire(),
    ContextSanitizer::class => DI\autowire(),
    LoggerInterface::class => DI\factory(
        static fn (RequestContext $context, ContextSanitizer $sanitizer): LoggerInterface => new JsonLogger($context, $sanitizer)
    ),
    CacheStoreInterface::class => DI\factory(static function (): CacheStoreInterface {
        return new FilesystemCacheStore(LIBOK_STORAGE . '/cache/app');
    }),
    RateLimiterInterface::class => DI\get(FixedWindowRateLimiter::class),
    RateLimitMiddleware::class => DI\autowire()
        ->constructorParameter('maxAttempts', 10)
        ->constructorParameter('windowSeconds', 900),
    AuthRateLimitMiddleware::class => DI\autowire(),
    UploadRateLimitMiddleware::class => DI\autowire(),
    MalwareScannerInterface::class => DI\get(NullMalwareScanner::class),
    ObjectStorageInterface::class => DI\factory(static function (MalwareScannerInterface $scanner): ObjectStorageInterface {
        $driver = strtolower((string) ($_ENV['STORAGE_DRIVER'] ?? 'local'));
        if ($driver === 's3') {
            return S3CompatibleStorage::fromEnvironment($scanner);
        }
        $root = (string) ($_ENV['STORAGE_PATH'] ?? LIBOK_STORAGE);

        return new LocalPrivateStorage($root, $scanner);
    }),
    FileStorageService::class => DI\autowire(),
    JwtService::class => DI\autowire(),
    PasswordService::class => DI\autowire(),
    SecretCipher::class => DI\factory(static fn (): SecretCipher => SecretCipher::fromEnvironment()),
    TotpService::class => DI\autowire(),
    AuditLogService::class => DI\autowire(),
    AuditMiddleware::class => DI\autowire(),
    IdempotencyMiddleware::class => DI\autowire(),
    OperatorMiddleware::class => DI\autowire(),
    OutboxWriterInterface::class => DI\autowire(DoctrineOutboxWriter::class),
    JobQueueInterface::class => DI\factory(static function (TenantContext $tenantContext): JobQueueInterface {
        $path = (string) ($_ENV['QUEUE_PATH'] ?? '');
        if ($path === '') {
            $path = LIBOK_STORAGE . '/queue';
        }

        return new FilesystemJobQueue($path, $tenantContext);
    }),
    MailerInterface::class => DI\factory(static function (JobQueueInterface $queue, LoggerInterface $logger): MailerInterface {
        $transport = strtolower((string) ($_ENV['MAIL_TRANSPORT'] ?? 'smtp'));
        if ($transport === 'null') {
            return new NullMailer();
        }

        return new MailerService($queue, $logger);
    }),
    InvitationMailerInterface::class => DI\autowire(InvitationMailer::class),
    AccountMailerInterface::class => DI\autowire(AccountMailer::class),
    OutboxPublisher::class => DI\autowire()
        ->constructorParameter('invitations', DI\get(SendInvitationUseCase::class))
        ->constructorParameter('accountLinks', DI\get(SendAccountLinkUseCase::class)),
    JobWorker::class => DI\factory(static function (
        JobQueueInterface $queue,
        MailerInterface $mailer,
        LoggerInterface $logger,
        OrganizationScope $scope,
    ): JobWorker {
        return new JobWorker($queue, [new EmailJobHandler($mailer)], $logger, $scope);
    }),
    KernelWorker::class => DI\autowire(),
    UserRepositoryInterface::class => DI\autowire(DoctrineUserRepository::class),
    RefreshTokenRepositoryInterface::class => DI\autowire(DoctrineRefreshTokenRepository::class),
    UserSessionRepositoryInterface::class => DI\autowire(DoctrineUserSessionRepository::class),
    AccountTokenRepositoryInterface::class => DI\autowire(DoctrineAccountTokenRepository::class),
    TwoFactorRepositoryInterface::class => DI\autowire(DoctrineTwoFactorRepository::class),
    AuditLogRepositoryInterface::class => DI\autowire(DoctrineAuditLogRepository::class),
    OrganizationRoleRepositoryInterface::class => DI\autowire(DoctrineOrganizationRoleRepository::class),
    PermissionCatalog::class => DI\factory(static fn (): PermissionCatalog => new PermissionCatalog(require __DIR__ . '/permissions.php')),
    AccessResolver::class => DI\autowire(),
    RoleSelector::class => DI\autowire(),
    CreateRoleUseCase::class => DI\autowire(),
    DeleteRoleUseCase::class => DI\autowire(),
    FindRoleUseCase::class => DI\autowire(),
    ListRolesUseCase::class => DI\autowire(),
    UpdateRoleUseCase::class => DI\autowire(),
    OrganizationInvitationRepositoryInterface::class => DI\autowire(DoctrineOrganizationInvitationRepository::class),
    InvitationAuthority::class => DI\autowire(),
    AcceptInvitationUseCase::class => DI\autowire(),
    CancelInvitationUseCase::class => DI\autowire(),
    CreateInvitationUseCase::class => DI\autowire(),
    InvitationMailing::class => DI\autowire(),
    ListInvitationsUseCase::class => DI\autowire(),
    OpenInvitationUseCase::class => DI\autowire(),
    ResendInvitationUseCase::class => DI\autowire(),
    SendInvitationUseCase::class => DI\autowire(),
    OrganizationMembershipRepositoryInterface::class => DI\autowire(DoctrineOrganizationMembershipRepository::class),
    ItemRepositoryInterface::class => DI\autowire(DoctrineItemRepository::class),
    SessionService::class => DI\autowire(),
    SignInGuard::class => DI\autowire(),
    TwoFactorCheck::class => DI\autowire(),
    TwoFactorSignIn::class => DI\autowire(),
    SetUpTwoFactorUseCase::class => DI\autowire(),
    ResetTwoFactorUseCase::class => DI\autowire(),
    ReencryptSecretsUseCase::class => DI\autowire(),
    LoginUserUseCase::class => DI\autowire(),
    LoginUseCase::class => DI\autowire(),
    LogoutUseCase::class => DI\autowire(),
    RefreshTokenUseCase::class => DI\autowire(),
    RegisterUserUseCase::class => DI\factory(static function (
        UserRepositoryInterface $users,
        PasswordService $passwords,
        OutboxWriterInterface $outbox,
        MailerInterface $mailer,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger,
    ): RegisterUserUseCase {
        return new RegisterUserUseCase($users, $passwords, $outbox, $mailer, $entityManager, $logger);
    }),
    ChangeEmailUseCase::class => DI\autowire(),
    ChangePasswordUseCase::class => DI\autowire(),
    ConfirmEmailUseCase::class => DI\autowire(),
    CurrentPassword::class => DI\autowire(),
    RequestAccountLinkUseCase::class => DI\autowire(),
    ResetPasswordUseCase::class => DI\autowire(),
    SendAccountLinkUseCase::class => DI\autowire(),
    ListUsersUseCase::class => DI\autowire(),
    FindUserUseCase::class => DI\autowire(),
    CreateUserUseCase::class => DI\autowire(),
    UpdateUserUseCase::class => DI\autowire(),
    DeleteUserUseCase::class => DI\autowire(),
    CreateMemberUseCase::class => DI\autowire(),
    FindMemberUseCase::class => DI\autowire(),
    ListMembersUseCase::class => DI\autowire(),
    RemoveMemberUseCase::class => DI\autowire(),
    UpdateMemberUseCase::class => DI\autowire(),
    CreateItemUseCase::class => DI\autowire(),
    ListItemsUseCase::class => DI\autowire(),
    FindItemUseCase::class => DI\autowire(),
    UpdateItemUseCase::class => DI\autowire(),
    DeleteItemUseCase::class => DI\autowire(),
    OrganizationScope::class => DI\autowire(),
    CrossOrganizationAccess::class => DI\autowire(),
    TransactionMiddleware::class => DI\autowire(),
    TenantResetMiddleware::class => DI\autowire(),
    TenantResolutionMiddleware::class => DI\autowire(),
    UserAdministrationMiddleware::class => DI\autowire(),
    HealthController::class => DI\autowire(),
    AuthController::class => DI\autowire(),
    ApiAuthController::class => DI\autowire(),
    ApiUserController::class => DI\autowire(),
    AccountController::class => DI\autowire(),
    AccountSecurityController::class => DI\autowire(),
    TwoFactorController::class => DI\autowire(),
    OrganizationController::class => DI\autowire(),
    RoleController::class => DI\autowire(),
    InvitationController::class => DI\autowire(),
    UploadController::class => DI\autowire(),
    ItemController::class => DI\autowire(),
    UserController::class => DI\autowire(),
]);

return $containerBuilder->build();
