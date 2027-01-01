<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;
use Tests\Support\Command;

/**
 * Someone else changes the row between the moment a request starts and the moment it checks.
 */
final class SimultaneousRoleChangesTest extends KernelTestCase
{
    /** @var array<string, string> */
    private array $users = [];
    private string $role;

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = $this->ensureSchema();
        $organization = new Organization('a', 'a');
        $role = new OrganizationRole($organization->getId(), 'Reader', MembershipRole::MEMBER, ['items.read']);
        $fixtures->persist($organization);
        $fixtures->flush();
        $fixtures->persist($role);
        $this->role = $role->getId();
        foreach ([MembershipRole::MANAGER, MembershipRole::MEMBER] as $level) {
            $user = new User($level->value, $level->value . '@example.test', 'unused');
            $fixtures->persist($user);
            $fixtures->persist(new OrganizationMembership($organization, $user, $level));
            $this->users[$level->value] = $user->getId();
        }
        $fixtures->flush();
    }

    public function testAPromotionIsNotOverwritten(): void
    {
        foreach (['PATCH' => '{"role":"member"}', 'DELETE' => ''] as $method => $body) {
            $status = $this->requestDuring("UPDATE organization_memberships SET role = 'admin' WHERE user_id = ?", $this->users['member'], $method, $body);
            self::assertSame('403', $status, $method);
            self::assertSame(
                ['role' => 'admin', 'status' => 'active'],
                PostgreSqlFixtures::connection()->fetchAssociative('SELECT role, status FROM organization_memberships WHERE user_id = ?', [$this->users['member']]),
            );
            PostgreSqlFixtures::connection()->executeStatement("UPDATE organization_memberships SET role = 'member' WHERE user_id = ?", [$this->users['member']]);
        }
    }

    public function testARoleThatGainsAPermissionIsCheckedAgain(): void
    {
        $status = $this->requestDuring(
            "UPDATE organization_roles SET permissions = '[\"items.read\", \"roles.manage\"]' WHERE id = ?",
            $this->role,
            'PATCH',
            '{"role_id":"' . $this->role . '"}',
        );

        self::assertSame('403', $status);
        self::assertNull(PostgreSqlFixtures::connection()->fetchOne('SELECT role_id FROM organization_memberships WHERE user_id = ?', [$this->users['member']]));
    }

    /**
     * Sends a request of the manager about the member while the change is not committed yet.
     */
    private function requestDuring(string $change, string $id, string $method, string $body): string
    {
        $token = $this->accessToken($this->users['manager']);
        $admin = PostgreSqlFixtures::connection();
        $admin->beginTransaction();
        $admin->executeStatement($change, [$id]);
        $finish = Command::start([
            'tests/Support/request.php', $token, $method, '/api/v1/users/' . $this->users['member'], $body,
        ]);
        try {
            $deadline = microtime(true) + 20;
            do {
                usleep(50_000);
                // Not pg_stat_activity: it does not change within a transaction.
                $waiting = (bool) $admin->fetchOne(
                    'SELECT EXISTS (SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid)))'
                );
            } while (!$waiting && microtime(true) < $deadline);
        } finally {
            $admin->commit();
        }
        $status = $finish();
        self::assertTrue($waiting, 'The request did not wait for the change: ' . $status);

        return $status;
    }
}
