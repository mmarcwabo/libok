<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Libok\Migrations\Version20270102120000;
use Libok\Migrations\Version20270103120000;
use Libok\Migrations\Version20270104120000;
use Libok\Migrations\Version20270105120000;
use Libok\Migrations\Version20270106120000;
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
        yield 'creates roles' => ['CREATE ROLE guard_app CREATEROLE', 'can bypass'];
        yield 'owns tables' => ['CREATE ROLE guard_app; CREATE TABLE guarded (id int); ALTER TABLE guarded OWNER TO guard_app', 'owns tables'];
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

    public function testGoingBackGivesNobodyMoreThanTheyHad(): void
    {
        $this->admin->executeStatement("INSERT INTO organizations (id, name, slug, status, created_at, updated_at) VALUES ('o', 'o', 'o', 'active', now(), now())");
        $member = ['files.upload', 'items.create', 'items.delete', 'items.read', 'items.update'];
        foreach ([
            'nothing' => [],
            'one-less' => array_slice($member, 1),
            'same' => $member,
            'more' => [...$member, 'users.read'],
        ] as $name => $permissions) {
            $this->admin->executeStatement("INSERT INTO organization_roles (id, organization_id, name, level, permissions, created_at, updated_at) VALUES (?, 'o', ?, 'admin', ?, now(), now())", [$name, $name, json_encode($permissions)]);
            $this->addHolder($name, 'active', $name);
        }
        $this->addHolder('removed', 'removed', 'same');
        $this->addHolder('built-in', 'active', null);
        $this->admin->executeStatement('SET LOCAL ROLE ' . $this->admin->quoteIdentifier((string) $_ENV['DB_MIGRATION_USER']));

        $this->execute('down', Version20270106120000::class);
        $this->execute('down', Version20270105120000::class);
        $this->execute('down', Version20270104120000::class);
        $this->execute('down', Version20270103120000::class);

        $this->admin->executeStatement('RESET ROLE');
        self::assertEquals([
            'built-in' => 'admin active',
            'more' => 'member active',
            'nothing' => 'member suspended',
            'one-less' => 'member suspended',
            'removed' => 'member removed',
            'same' => 'member active',
        ], $this->admin->fetchAllKeyValue("SELECT id, role || ' ' || status FROM organization_memberships"));
    }

    private function addHolder(string $id, string $status, ?string $roleId): void
    {
        $this->admin->executeStatement("INSERT INTO users (id, name, email, password, created_at, status, roles) VALUES (?, 'u', ?, 'x', now(), 'active', '[]')", [$id, $id . '@example.test']);
        $this->admin->executeStatement("INSERT INTO organization_memberships (id, organization_id, user_id, status, role, role_id, is_default, created_at, updated_at) VALUES (?, 'o', ?, ?, 'admin', ?, false, now(), now())", [$id, $id, $status, $roleId]);
    }

    /**
     * A common earlier setup: GRANT ALL on everything, partly passed on by the application.
     */
    public function testAnUpgradeRemovesEarlierRightsAndRepairsOldEvents(): void
    {
        $owner = $this->admin->quoteIdentifier((string) $_ENV['DB_MIGRATION_USER']);
        $application = $this->admin->quoteIdentifier($this->applicationRole);
        $this->admin->executeStatement('SET LOCAL ROLE ' . $owner);
        $this->execute('down', Version20270106120000::class);
        $this->execute('down', Version20270105120000::class);
        $this->execute('down', Version20270104120000::class);
        $this->execute('down', Version20270103120000::class);
        $this->execute('down');
        $this->admin->executeStatement('GRANT ALL ON ALL TABLES IN SCHEMA public TO ' . $application . ' WITH GRANT OPTION');
        $this->admin->executeStatement('CREATE TABLE of_the_product (id int)');
        $this->admin->executeStatement('GRANT ALL ON of_the_product TO ' . $application);
        $this->admin->executeStatement('SET LOCAL ROLE ' . $application);
        $this->admin->executeStatement('GRANT SELECT ON items TO PUBLIC');
        $this->admin->executeStatement("INSERT INTO outbox_events (id, type, payload, organization_id, status, attempts, max_attempts, available_at, created_at) VALUES ('old', 't', '[]', '', 'pending', 0, 5, now(), now())");
        $this->admin->executeStatement('SET LOCAL ROLE ' . $owner);

        $this->execute('up');

        $this->admin->executeStatement('RESET ROLE');
        self::assertSame([], $this->admin->fetchFirstColumn(
            "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind = 'r'
             AND (has_table_privilege(?, oid, 'TRUNCATE') OR (relname = 'audit_logs' AND has_table_privilege(?, oid, 'UPDATE, DELETE')))",
            [$this->applicationRole, $this->applicationRole],
        ));
        // Rights on the tables of the product are its own business.
        self::assertTrue($this->admin->fetchOne("SELECT has_table_privilege(?, 'of_the_product', 'SELECT')", [$this->applicationRole]));
        self::assertNull($this->admin->fetchOne("SELECT organization_id FROM outbox_events WHERE id = 'old'"));
    }

    /** @param class-string<Version20270102120000|Version20270103120000|Version20270104120000|Version20270105120000|Version20270106120000> $version */
    private function execute(string $direction, string $version = Version20270102120000::class): void
    {
        $migration = new $version($this->admin, new NullLogger());
        $migration->{$direction}(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->admin->executeStatement($query->getStatement());
        }
    }

    private function migrateUp(): void
    {
        (new Version20270102120000($this->admin, new NullLogger()))->up(new Schema());
    }
}
