<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Core\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestSession;

abstract class KernelTestCase extends TestCase
{
    /** When set, every request goes through this one instance, as in a long-running process. */
    protected ?Application $sharedApplication = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRateLimitCache();
        $this->resetSharedState();
    }

    protected function tearDown(): void
    {
        $this->sharedApplication = null;
        $this->resetSharedState();
        // Each PostgreSQL boot opens a connection; free those held by reference cycles.
        gc_collect_cycles();
        parent::tearDown();
    }

    /**
     * In-memory SQLite shares one entity manager and tenant context for the whole run.
     */
    private function resetSharedState(): void
    {
        if (!function_exists('isMemorySqlite') || !isMemorySqlite()) {
            return;
        }
        sharedTenantContext()->reset();
        $entityManager = buildEntityManager();
        if ($entityManager->getFilters()->isEnabled('tenant')) {
            $entityManager->getFilters()->disable('tenant');
        }
        $entityManager->clear();
    }

    /**
     * Requests clear the entity manager, so stored records are always reloaded here
     * instead of reusing objects from before a request.
     */
    protected function addMembership(
        string $organizationId,
        string $email,
        MembershipRole $role,
        bool $default = true,
    ): void {
        $entityManager = $this->entityManager();
        $organization = $entityManager->find(Organization::class, $organizationId);
        $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(Organization::class, $organization);
        self::assertInstanceOf(User::class, $user);
        $membership = new OrganizationMembership($organization, $user, $role);
        $membership->setDefault($default);
        $entityManager->persist($membership);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Signs someone in without a password.
     *
     * @param list<string> $roles
     */
    protected function accessToken(string $userId, array $roles = []): string
    {
        return TestSession::accessToken($this->entityManager()->getConnection(), $userId, $roles);
    }

    /**
     * As the link in the email does. AccountSecurityHttpTest checks the link itself.
     */
    protected function confirmEmail(string $email): void
    {
        $this->entityManager()->getConnection()->update('users', ['email_confirmation_pending' => 0], ['email' => $email]);
    }

    /**
     * To prepare and inspect data. On PostgreSQL it bypasses the policies that the
     * application under test is subject to.
     */
    protected function entityManager(): EntityManagerInterface
    {
        if (!isMemorySqlite()) {
            return PostgreSqlFixtures::entityManager();
        }
        $container = require dirname(__DIR__, 2) . '/config/services.php';

        return $container->get(EntityManagerInterface::class);
    }

    protected function bootApplication(): Application
    {
        if (!defined('LIBOK_ROOT')) {
            require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
        }

        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/config/app.php';

        return $app;
    }

    protected function ensureSchema(): EntityManagerInterface
    {
        if (!defined('LIBOK_ROOT')) {
            require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
        }

        require_once dirname(__DIR__, 2) . '/config/services.php';
        if (!isMemorySqlite()) {
            if (!str_ends_with((string) ($_ENV['DB_NAME'] ?? ''), '_test')) {
                self::fail('Tests drop every table: DB_NAME must end with _test.');
            }
            PostgreSqlFixtures::reset();

            return $this->entityManager();
        }
        $entityManager = $this->entityManager();
        $connection = $entityManager->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $tool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $entityManager->clear();

        return $entityManager;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed>|null $json
     */
    protected function jsonRequest(
        string $method,
        string $uri,
        array $headers = [],
        array $cookies = [],
        ?array $json = null,
    ): Response {
        // As browsers do. A test can send another one.
        $server = ['HTTP_ORIGIN' => 'http://localhost'];
        foreach ($headers as $name => $value) {
            $headerKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            $server[$headerKey] = $value;
        }
        $content = null;
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = json_encode($json, JSON_THROW_ON_ERROR);
        }
        $request = Request::create($uri, $method, [], $cookies, [], $server, $content);

        return ($this->sharedApplication ?? $this->bootApplication())->handle($request);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $parameters
     * @param array<string, \Symfony\Component\HttpFoundation\File\UploadedFile> $files
     */
    protected function kernelRequest(
        string $method,
        string $uri,
        array $headers = [],
        array $cookies = [],
        array $parameters = [],
        array $files = [],
    ): Response {
        // As browsers do. A test can send another one.
        $server = ['HTTP_ORIGIN' => 'http://localhost'];
        foreach ($headers as $name => $value) {
            $headerKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            $server[$headerKey] = $value;
        }
        $request = Request::create($uri, $method, $parameters, $cookies, $files, $server);

        return ($this->sharedApplication ?? $this->bootApplication())->handle($request);
    }

    /**
     * @return array<string, string>
     */
    protected function cookiesFrom(Response $response): array
    {
        $cookies = [];
        foreach ($response->headers->all('set-cookie') as $header) {
            if (preg_match('/^([^=]+)=([^;]*)/', $header, $matches) === 1) {
                $cookies[rawurldecode($matches[1])] = rawurldecode($matches[2]);
            }
        }

        return array_filter($cookies, static fn (string $value): bool => $value !== '');
    }

    protected function clearRateLimitCache(): void
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache/app';
        if (!is_dir($dir)) {
            return;
        }
        $files = glob($dir . '/*.cache') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
    }

    /** @return array<string, mixed> */
    protected function decode(string $content): array
    {
        $payload = json_decode($content, true);
        self::assertIsArray($payload);

        return $payload;
    }
}
