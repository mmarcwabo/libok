<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;
use Tests\Support\Command;

final class SimultaneousInvitationsTest extends KernelTestCase
{
    private string $owner;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = $this->ensureSchema();
        $organization = new Organization('a', 'a');
        $owner = new User('owner', 'owner@example.test', 'unused');
        $fixtures->persist($organization);
        $fixtures->persist($owner);
        $fixtures->flush();
        $fixtures->persist(new OrganizationMembership($organization, $owner, MembershipRole::OWNER));
        $invitation = new OrganizationInvitation($organization->getId(), 'new@example.test', MembershipRole::ADMIN, $owner);
        $this->token = $invitation->issueToken();
        $fixtures->persist($invitation);
        $fixtures->flush();
        $this->owner = $owner->getId();
    }

    public function testALinkUsedTwiceAtOnceWorksOnce(): void
    {
        $statuses = $this->duringLock('SELECT 1 FROM organization_invitations FOR UPDATE', 2);

        self::assertEqualsCanonicalizing(['200', '404'], $statuses);
        self::assertSame(1, (int) PostgreSqlFixtures::connection()->fetchOne("SELECT COUNT(*) FROM users WHERE email = 'new@example.test'"));
    }

    public function testACancellationAtTheSameMomentWins(): void
    {
        self::assertSame(['404'], $this->duringLock('DELETE FROM organization_invitations', 1));
    }

    public function testALinkReplacedAtTheSameMomentIsRefused(): void
    {
        self::assertSame(['404'], $this->duringLock('UPDATE organization_invitations SET token_hash = NULL', 1));
    }

    public function testARemovalOfTheInviterAtTheSameMomentWins(): void
    {
        self::assertSame(['404'], $this->duringLock("UPDATE organization_memberships SET status = 'removed' WHERE user_id = '{$this->owner}'", 1));
        self::assertSame(0, (int) PostgreSqlFixtures::connection()->fetchOne("SELECT COUNT(*) FROM users WHERE email = 'new@example.test'"));
    }

    /**
     * Both requests touch the same rows, and wait half-way. In another order: a deadlock.
     */
    public function testDeletingTheInviterAtTheSameMomentDoesNotDeadlock(): void
    {
        $platform = new User('platform', 'platform@example.test', 'unused', [User::ROLE_SUPER_ADMIN]);
        $this->save($platform);

        self::assertSame(['204', '404'], $this->acceptDuring('', [$this->accessToken($platform->getId()), 'DELETE', '/api/v1/users/' . $this->owner], otherFirst: true));
    }

    public function testRemovingTheInvitedPersonAtTheSameMomentDoesNotDeadlock(): void
    {
        $user = new User('new', 'new@example.test', 'unused');
        $user->markPasswordSetByOwner();
        $organization = $this->entityManager()->getRepository(Organization::class)->findOneBy(['slug' => 'a']);
        self::assertInstanceOf(Organization::class, $organization);
        $this->save($user);
        PostgreSqlFixtures::connection()->executeStatement(
            "INSERT INTO organization_memberships (id, organization_id, user_id, status, role, is_default, created_at, updated_at) VALUES ('m', ?, ?, 'active', 'member', true, now(), now())",
            [$organization->getId(), $user->getId()],
        );

        self::assertSame(['409', '204'], $this->acceptDuring($this->accessToken($user->getId()), [$this->accessToken($this->owner), 'DELETE', '/api/v1/users/' . $user->getId()]));
    }

    public function testTheSameEmailTakenAtTheSameMomentIsNotAServerError(): void
    {
        self::assertSame(['409'], $this->duringLock(
            "INSERT INTO users (id, name, email, password, created_at, status, roles) VALUES ('other', 'x', 'new@example.test', 'x', now(), 'active', '[]')",
            1,
        ));
    }

    public function testTwoWorkersDoNotTakeTheSameEvent(): void
    {
        $fixtures = $this->entityManager();
        $events = [];
        foreach (['-2 minutes', '-1 minute'] as $age) {
            $event = new OutboxEvent('unknown', []);
            $fixtures->persist($event);
            $fixtures->flush();
            PostgreSqlFixtures::connection()->executeStatement('UPDATE outbox_events SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable($age))->format(DATE_ATOM), $event->getId()]);
            $events[] = $event->getId();
        }

        // Two workers, each with a connection and a transaction of its own.
        $claim = static function (): ?array {
            $container = require dirname(__DIR__, 2) . '/config/services.php';
            $connection = $container->get(EntityManagerInterface::class)->getConnection();
            $connection->beginTransaction();
            $connection->executeStatement("SET LOCAL lock_timeout = '2s'");

            return [$container->get(CrossOrganizationAccess::class)->claimOutboxEvent(), $connection, $container->get(OrganizationScope::class)];
        };
        [$first, $firstConnection] = $claim();
        [$second, $secondConnection] = $claim();
        [$third, $thirdConnection] = $claim();
        foreach ([$firstConnection, $secondConnection, $thirdConnection] as $connection) {
            $connection->commit();
        }

        self::assertSame([...$events, null], [$first['id'] ?? null, $second['id'] ?? null, $third['id'] ?? null]);
        self::assertSame([1, 1], PostgreSqlFixtures::connection()->fetchFirstColumn('SELECT attempts FROM outbox_events'));
    }

    private function save(User $user): void
    {
        $fixtures = $this->entityManager();
        $fixtures->persist($user);
        $fixtures->flush();
    }

    /**
     * Starts an acceptance and another request, one after the other, while the membership of
     * who invited is locked. Then lets both go on.
     *
     * @param list<string> $other access token, method, address
     * @return list<string> the two statuses, in the order of the start
     */
    private function acceptDuring(string $accessToken, array $other, bool $otherFirst = false): array
    {
        $admin = PostgreSqlFixtures::connection();
        $admin->beginTransaction();
        $admin->executeStatement('SELECT 1 FROM organization_memberships WHERE user_id = ? FOR UPDATE', [$this->owner]);
        $body = (string) json_encode(['token' => $this->token, 'name' => 'New', 'password' => 'password123']);
        $requests = [[$accessToken, 'POST', '/api/v1/invitations/accept', $body], [...$other, '']];
        $finish = [];
        foreach ($otherFirst ? array_reverse($requests) : $requests as $number => $request) {
            $finish[] = Command::start(['tests/Support/request.php', ...$request]);
            $deadline = microtime(true) + 20;
            do {
                usleep(50_000);
                $waiting = (int) $admin->fetchOne(
                    'SELECT COUNT(DISTINCT l.pid) FROM pg_locks l WHERE NOT l.granted AND EXISTS (
                         SELECT FROM pg_locks d WHERE d.pid = l.pid AND d.database = (SELECT oid FROM pg_database WHERE datname = current_database()))'
                );
            } while ($waiting <= $number && microtime(true) < $deadline);
            self::assertSame($number + 1, $waiting, 'The request did not wait.');
        }
        $admin->commit();

        return array_map(static fn (\Closure $wait): string => $wait(), $finish);
    }

    /**
     * Accepts the invitation in processes of their own while $change is not committed yet.
     *
     * @return list<string> the statuses
     */
    private function duringLock(string $change, int $requests): array
    {
        $admin = PostgreSqlFixtures::connection();
        $admin->beginTransaction();
        $admin->executeStatement($change);
        $body = (string) json_encode(['token' => $this->token, 'name' => 'New', 'password' => 'password123']);
        $running = [];
        for ($i = 0; $i < $requests; ++$i) {
            $running[] = Command::start(['tests/Support/request.php', '', 'POST', '/api/v1/invitations/accept', $body]);
        }
        try {
            $deadline = microtime(true) + 20;
            do {
                usleep(50_000);
                // One waits for this transaction, and a second one for the first.
                $waiting = (int) $admin->fetchOne(
                    'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted
                     AND (pg_backend_pid() = ANY (pg_blocking_pids(pid)) OR EXISTS (
                         SELECT FROM unnest(pg_blocking_pids(pid)) AS blocker WHERE pg_backend_pid() = ANY (pg_blocking_pids(blocker))))'
                );
            } while ($waiting < $requests && microtime(true) < $deadline);
        } finally {
            $admin->commit();
        }
        $statuses = array_map(static fn (\Closure $finish): string => $finish(), $running);
        self::assertSame($requests, $waiting, 'The requests did not wait: ' . implode(', ', $statuses));

        return $statuses;
    }
}
