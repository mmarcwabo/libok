<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Libok\Migrations\Version20270102120000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;

/**
 * The migration stops before any change when isolation could not work. Roles and schema
 * changes made here are rolled back.
 */
final class MigrationGuardTest extends KernelTestCase
{
    private Connection $admin;
    private string $applicationRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureSchema();
        $this->applicationRole = (string) $_ENV['DB_USER'];
        $this->admin = PostgreSqlFixtures::connection();
        $this->admin->beginTransaction();
    }

    protected function tearDown(): void
    {
        $_ENV['DB_USER'] = $this->applicationRole;
        $this->admin->rollBack();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsafeRoles(): iterable
    {
        yield 'missing' => ['SELECT 1', 'does not exist'];
        yield 'superuser' => ['CREATE ROLE guard_app SUPERUSER', 'can bypass'];
        yield 'bypasses policies' => ['CREATE ROLE guard_app BYPASSRLS', 'can bypass'];
        yield 'member of a role that bypasses' => [
            'CREATE ROLE guard_parent BYPASSRLS; CREATE ROLE guard_app IN ROLE guard_parent', 'can bypass',
        ];
        yield 'member of the migration role' => ['CREATE ROLE guard_app IN ROLE %s', 'acts as, the migration role'];
    }

    #[DataProvider('unsafeRoles')]
    public function testAnUnsafeApplicationRoleStopsTheMigration(string $setUp, string $message): void
    {
        $owner = $this->admin->quoteIdentifier((string) $_ENV['DB_MIGRATION_USER']);
        $this->admin->executeStatement(str_replace('%s', $owner, $setUp));
        $this->admin->executeStatement('SET LOCAL ROLE ' . $owner);
        $_ENV['DB_USER'] = 'guard_app';

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage($message);
        $this->migrateUp();
    }

    public function testAnItemWithoutAnOrganizationStopsTheMigration(): void
    {
        $this->admin->executeStatement('ALTER TABLE items ALTER organization_id DROP NOT NULL');
        $this->admin->executeStatement("INSERT INTO items (id, title, created_at) VALUES ('orphan', 'x', now())");

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('1 item(s) have no valid organization.');
        $this->migrateUp();
    }

    private function migrateUp(): void
    {
        (new Version20270102120000($this->admin, new NullLogger()))->up(new Schema());
    }
}
