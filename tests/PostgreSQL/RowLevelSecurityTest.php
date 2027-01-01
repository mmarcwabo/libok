<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\AuditLog;
use Libok\Domain\Entities\IdempotencyKey;
use Libok\Domain\Entities\Item;
use Libok\Domain\Entities\ItemNote;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Infrastructure\Persistence\TenantConnection;
use Libok\Infrastructure\Tenancy\CrossOrganizationCase;
use Libok\Infrastructure\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;

/**
 * Raw SQL with the application role and no PHP filter: only the database can refuse.
 */
final class RowLevelSecurityTest extends KernelTestCase
{
    private const TENANT_TABLES = [
        'items', 'item_notes', 'organization_memberships', 'organization_roles', 'organization_invitations', 'outbox_events', 'idempotency_keys', 'audit_logs',
    ];

    private Connection $application;
    private TenantContext $context;

    /** @var array<string, string> */
    private array $organizations = [];

    /** @var array<string, string> */
    private array $items = [];

    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = $this->ensureSchema();
        $shared = new User('Shared', 'shared@example.test', 'unused');
        $fixtures->persist($shared);
        foreach (['a', 'b'] as $slug) {
            $organization = new Organization($slug, $slug);
            $item = new Item('Item of ' . $slug);
            $item->setOrganizationId($organization->getId());
            $fixtures->persist($organization);
            $fixtures->persist($item);
            $fixtures->flush();
            $audit = new AuditLog();
            $audit->setId($organization->getId());
            $audit->setAction('seed');
            $audit->setObjectType('items');
            $audit->setPayload([]);
            $audit->setIpAddress('internal');
            $audit->setCreatedAt(new \DateTimeImmutable());
            $audit->recordInOrganization($organization->getId());
            foreach ([
                new OrganizationRole($organization->getId(), 'Role of ' . $slug, MembershipRole::MEMBER, []),
                $invitation = new OrganizationInvitation($organization->getId(), 'new@example.test', MembershipRole::MEMBER, $shared),
                new ItemNote($item, 'Note of ' . $slug),
                new OrganizationMembership($organization, $shared, MembershipRole::MEMBER),
                new OutboxEvent('unknown', [], organizationId: $organization->getId()),
                new IdempotencyKey('key', $organization->getId(), '', 'hash', new \DateTimeImmutable('+1 day')),
                $audit,
            ] as $row) {
                $fixtures->persist($row);
            }
            $this->tokens[$slug] = $invitation->issueToken();
            $fixtures->flush();
            $this->organizations[$slug] = $organization->getId();
            $this->items[$slug] = $item->getId();
        }

        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $this->application = $container->get(EntityManagerInterface::class)->getConnection();
        $this->context = $container->get(TenantContext::class);
        self::assertInstanceOf(TenantConnection::class, $this->application);
        self::assertSame($_ENV['DB_USER'], $this->application->fetchOne('SELECT current_user'));
    }

    protected function tearDown(): void
    {
        while ($this->application->isTransactionActive()) {
            $this->application->rollBack();
        }
        $this->application->close();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function tenantTables(): iterable
    {
        foreach (self::TENANT_TABLES as $table) {
            yield $table => [$table];
        }
    }

    #[DataProvider('tenantTables')]
    public function testASelectWithoutAConditionReturnsOnlyTheCurrentOrganization(string $table): void
    {
        $this->actIn('a');

        self::assertSame(
            [$this->organizations['a']],
            $this->application->fetchFirstColumn("SELECT organization_id FROM {$table}"),
        );
    }

    #[DataProvider('tenantTables')]
    public function testWithoutAnOrganizationNothingIsReadable(string $table): void
    {
        self::assertSame(0, (int) $this->application->fetchOne("SELECT COUNT(*) FROM {$table}"));
        $this->application->beginTransaction();
        self::assertSame(0, (int) $this->application->fetchOne("SELECT COUNT(*) FROM {$table}"));
        $this->application->commit();
        // A setting that was used once reads back as an empty string, not as null.
        $this->actIn('a');
        $this->application->commit();
        $this->context->reset();
        self::assertSame(0, (int) $this->application->fetchOne("SELECT COUNT(*) FROM {$table}"));
    }

    #[DataProvider('tenantTables')]
    public function testWithoutAnOrganizationNothingIsWritable(string $table): void
    {
        $before = $this->snapshot($table);
        $this->assertChangesNothing("UPDATE {$table} SET id = id");
        $this->assertChangesNothing("DELETE FROM {$table}");
        foreach ([$this->organizations['a'], ''] as $organizationId) {
            $this->assertRefused(...$this->insertInto($table, $organizationId));
        }
        self::assertSame($before, $this->snapshot($table));
    }

    #[DataProvider('tenantTables')]
    public function testAnotherOrganizationCannotBeWritten(string $table): void
    {
        $before = $this->snapshot($table);
        $foreign = $this->organizations['b'];
        $this->actIn('a');

        $this->assertChangesNothing("UPDATE {$table} SET id = id WHERE organization_id = '{$foreign}'");
        $this->assertChangesNothing("DELETE FROM {$table} WHERE organization_id = '{$foreign}'");
        $this->assertRefused(...$this->insertInto($table, $foreign));
        $this->assertRefused("UPDATE {$table} SET organization_id = '{$foreign}'");

        self::assertSame($before, $this->snapshot($table));
    }

    public function testARowCannotMoveEvenForARoleThatBypassesPolicies(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('A row cannot move to another organization.');
        PostgreSqlFixtures::connection()->executeStatement(
            'UPDATE items SET organization_id = ? WHERE id = ?',
            [$this->organizations['b'], $this->items['a']],
        );
    }

    public function testAReferenceToAnotherOrganizationIsRefused(): void
    {
        $insert = 'INSERT INTO item_notes (id, organization_id, item_id, body, created_at) VALUES (?, ?, ?, ?, now())';
        $this->actIn('a');
        self::assertSame(1, $this->application->executeStatement(
            $insert,
            ['own', $this->organizations['a'], $this->items['a'], 'x'],
        ));
        $this->assertRefused($insert, ['foreign', $this->organizations['a'], $this->items['b'], 'x'], '23503');
    }

    public function testAMembershipCannotUseARoleOfAnotherOrganization(): void
    {
        $roles = PostgreSqlFixtures::connection()->fetchAllKeyValue('SELECT organization_id, id FROM organization_roles');
        $this->actIn('a');
        self::assertSame(1, $this->application->executeStatement(
            'UPDATE organization_memberships SET role_id = ?',
            [$roles[$this->organizations['a']]],
        ));
        $this->assertRefused('UPDATE organization_memberships SET role_id = ?', [$roles[$this->organizations['b']]], '23503');
    }

    public function testATokenShowsItsInvitationOnlyAndChangesNothing(): void
    {
        $this->application->beginTransaction();
        $this->context->during(CrossOrganizationCase::INVITATION, function (): void {
            self::assertSame(
                [$this->organizations['a']],
                $this->application->fetchFirstColumn('SELECT organization_id FROM organization_invitations'),
            );
            $this->assertChangesNothing("UPDATE organization_invitations SET role = 'owner'");
            $this->assertChangesNothing('DELETE FROM organization_invitations');
            self::assertSame(0, (int) $this->application->fetchOne('SELECT COUNT(*) FROM organization_memberships'));
        }, OrganizationInvitation::hash($this->tokens['a']));
        self::assertSame(0, (int) $this->application->fetchOne('SELECT COUNT(*) FROM organization_invitations'));
    }

    public function testAnInvitationCannotUseARoleOfAnotherOrganization(): void
    {
        $roles = PostgreSqlFixtures::connection()->fetchAllKeyValue('SELECT organization_id, id FROM organization_roles');
        $this->actIn('a');
        $this->assertRefused('UPDATE organization_invitations SET role_id = ?', [$roles[$this->organizations['b']]], '23503');
    }

    public function testTheAuditLogCannotBeChanged(): void
    {
        $this->actIn('a');
        $this->assertRefused("UPDATE audit_logs SET action = 'x'");
        $this->assertRefused('DELETE FROM audit_logs');
    }

    public function testEveryTableWithAnOrganizationHasForcedPolicies(): void
    {
        $tables = $this->application->fetchAllAssociative(<<<'SQL'
            SELECT c.relname AS name, c.relrowsecurity AND c.relforcerowsecurity AS forced,
                   (SELECT COUNT(*) FROM pg_policy p WHERE p.polrelid = c.oid) AS policies,
                   EXISTS (SELECT FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'keep_organization' AND t.tgenabled = 'O') AS fixed
            FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'organization_id' AND NOT a.attisdropped
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
            SQL);

        self::assertEqualsCanonicalizing(self::TENANT_TABLES, array_column($tables, 'name'), 'Add the new table to this test.');
        foreach ($tables as $table) {
            self::assertTrue($table['forced'], $table['name'] . ' has no forced row-level security: call protectTenantTable().');
            self::assertGreaterThan(0, $table['policies'], $table['name'] . ' has no policy.');
            self::assertTrue($table['fixed'], $table['name'] . ' lets a row move to another organization.');
        }
    }

    /**
     * Any view or function that runs with its owner's rights would go around the policies.
     */
    public function testNothingRunsWithMoreRightsThanTheApplication(): void
    {
        self::assertSame([], $this->application->fetchFirstColumn(
            "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('v', 'm')
             UNION ALL SELECT proname FROM pg_proc WHERE pronamespace = 'public'::regnamespace AND prosecdef"
        ));
    }

    public function testTheApplicationRoleOwnsNothingAndCannotBypassPolicies(): void
    {
        $role = $this->application->fetchAssociative(
            'SELECT rolsuper, rolbypassrls, rolcreaterole, rolcreatedb FROM pg_roles WHERE rolname = current_user'
        );
        self::assertSame(
            ['rolsuper' => false, 'rolbypassrls' => false, 'rolcreaterole' => false, 'rolcreatedb' => false],
            $role,
        );
        self::assertSame(0, (int) $this->application->fetchOne(
            "SELECT COUNT(*) FROM pg_class WHERE relnamespace = 'public'::regnamespace AND pg_has_role(current_user, relowner, 'MEMBER')"
        ));
        self::assertSame(0, (int) $this->application->fetchOne(
            'SELECT COUNT(*) FROM pg_roles WHERE (rolsuper OR rolbypassrls) AND pg_has_role(current_user, oid, \'MEMBER\')'
        ));
        $this->assertRefused('ALTER TABLE items DISABLE ROW LEVEL SECURITY');
        $this->assertRefused('TRUNCATE items');
        $this->assertRefused('CREATE TABLE copied (id int)');
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/health/ready')->getStatusCode());
    }

    public function testReadinessRefusesARoleThatBypassesPolicies(): void
    {
        $user = $_ENV['DB_USER'];
        $password = $_ENV['DB_PASSWORD'];
        try {
            PostgreSqlFixtures::connection()->executeStatement("GRANT TRUNCATE ON items TO \"{$user}\"");
            try {
                self::assertSame(503, $this->jsonRequest('GET', '/api/v1/health/ready')->getStatusCode());
            } finally {
                PostgreSqlFixtures::connection()->executeStatement("REVOKE TRUNCATE ON items FROM \"{$user}\"");
            }
            foreach (['DB_FIXTURE', 'DB_MIGRATION'] as $unsafe) {
                $_ENV['DB_USER'] = $_ENV[$unsafe . '_USER'];
                $_ENV['DB_PASSWORD'] = $_ENV[$unsafe . '_PASSWORD'];
                $response = $this->jsonRequest('GET', '/api/v1/health/ready');
                self::assertSame(503, $response->getStatusCode());
                self::assertStringContainsString('database_role', (string) $response->getContent());
            }
        } finally {
            $_ENV['DB_USER'] = $user;
            $_ENV['DB_PASSWORD'] = $password;
        }
    }

    public function testAPersonSeesOnlyTheirOwnMembershipsBeforeChoosingAnOrganization(): void
    {
        $shared = (string) PostgreSqlFixtures::connection()->fetchOne('SELECT user_id FROM organization_memberships LIMIT 1');
        $count = 'SELECT COUNT(*) FROM organization_memberships';
        $this->context->identify($shared);
        $this->application->beginTransaction();
        self::assertSame(2, (int) $this->application->fetchOne($count));
        $this->assertChangesNothing("UPDATE organization_memberships SET role = 'owner'");
        $this->context->identify('someone-else');
        self::assertSame(0, (int) $this->application->fetchOne($count));
        $this->context->identify($shared);
        $this->context->resolveForJob($this->organizations['a']);
        self::assertSame(1, (int) $this->application->fetchOne($count));
    }

    /**
     * A named case opens its own rows, nothing else, and closes when the work ends.
     */
    public function testANamedCaseIsNarrow(): void
    {
        $published = new OutboxEvent('unknown', [], organizationId: $this->organizations['a']);
        $published->markPublished();
        $fixtures = $this->entityManager();
        $fixtures->persist($published);
        $fixtures->flush();

        $this->application->beginTransaction();
        foreach (CrossOrganizationCase::cases() as $case) {
            $visible = $this->context->during($case, function (): array {
                $counts = [];
                foreach (self::TENANT_TABLES as $table) {
                    $counts[$table] = (int) $this->application->fetchOne("SELECT COUNT(*) FROM {$table}");
                }
                $this->assertRefused('UPDATE outbox_events SET payload = \'["x"]\', status = \'published\'', [], null);
                $this->assertRefused(...$this->insertInto('items', $this->organizations['a']));

                return array_filter($counts);
            }, 'nobody');
            self::assertSame($case === CrossOrganizationCase::OUTBOX_DISPATCH ? ['outbox_events' => 2] : [], $visible);
            self::assertSame(0, (int) $this->application->fetchOne('SELECT COUNT(*) FROM outbox_events'));
        }
    }

    private function actIn(string $slug): void
    {
        $this->context->resolveForJob($this->organizations[$slug]);
        $this->application->beginTransaction();
    }

    /**
     * @param list<string|null> $parameters
     */
    private function assertRefused(string $sql, array $parameters = [], ?string $state = '42501'): void
    {
        $transaction = $this->application->isTransactionActive();
        $transaction ? $this->application->executeStatement('SAVEPOINT attempt') : $this->application->beginTransaction();
        $refused = null;
        $affected = null;
        try {
            $affected = $this->application->executeStatement($sql, $parameters);
        } catch (DatabaseException $error) {
            $refused = $error;
        }
        $transaction ? $this->application->executeStatement('ROLLBACK TO SAVEPOINT attempt') : $this->application->rollBack();
        if ($state === null && $refused === null) {
            self::assertSame(0, $affected, 'Not refused: ' . $sql);

            return;
        }
        self::assertInstanceOf(DatabaseException\DriverException::class, $refused, 'Not refused: ' . $sql);
        self::assertSame($state ?? '42501', $refused->getSQLState(), $refused->getMessage());
    }

    /** Refused outright, or no row is affected. */
    private function assertChangesNothing(string $sql): void
    {
        $this->assertRefused($sql, [], null);
    }

    /** @return array{string, list<string|null>} */
    private function insertInto(string $table, string $organizationId): array
    {
        // A copy of a real row, so that only the policy can refuse it.
        $row = PostgreSqlFixtures::connection()->fetchAssociative("SELECT * FROM {$table} LIMIT 1");
        self::assertIsArray($row);
        $row['id'] = 'copy';
        $row['organization_id'] = $organizationId;
        foreach ($row as $column => $value) {
            $row[$column] = is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? null : (string) $value);
        }

        return [
            "INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES ('
                . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(string $table): array
    {
        return PostgreSqlFixtures::connection()->fetchAllAssociative("SELECT * FROM {$table} ORDER BY id");
    }
}
