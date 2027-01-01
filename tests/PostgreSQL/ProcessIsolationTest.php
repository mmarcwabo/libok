<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\JobHandlerInterface;
use Libok\Domain\Entities\Item;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Middleware\TransactionMiddleware;
use Libok\Infrastructure\Queue\FilesystemJobQueue;
use Libok\Infrastructure\Queue\JobWorker;
use Libok\Infrastructure\Queue\OutboxPublisher;
use Libok\Infrastructure\Services\JwtService;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Libok\Infrastructure\Tenancy\TenantContext;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;

/**
 * One process, one connection, several organizations.
 */
final class ProcessIsolationTest extends KernelTestCase
{
    /** @var array<string, string> */
    private array $organizations = [];

    /** @var array<string, array<string, string>> */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = $this->ensureSchema();
        foreach (['a', 'b'] as $slug) {
            $organization = new Organization($slug, $slug);
            $user = new User($slug, $slug . '@example.test', 'unused');
            $item = new Item('Item of ' . $slug);
            $item->setOrganizationId($organization->getId());
            $fixtures->persist($organization);
            $fixtures->persist($user);
            $fixtures->persist($item);
            $fixtures->flush();
            $this->organizations[$slug] = $organization->getId();
            $this->addMembership($organization->getId(), $slug . '@example.test', MembershipRole::OWNER);
            $this->cookies[$slug] = [
                'access_token' => (new JwtService())->issueAccessToken($user->getId(), $user->getRoleNames()),
            ];
        }
    }

    public function testTwoRequestsThenADatabaseErrorThenTwoMoreDoNotLeak(): void
    {
        $this->sharedApplication = $this->bootApplication();
        $this->assertEachSeesOnlyItsOwn();

        // PostgreSQL refuses this text, which aborts the transaction and closes the entity manager.
        $error = $this->kernelRequest('POST', '/api/v1/auth/register', [], [], [
            'name' => "x\xff", 'email' => 'x@example.test', 'password' => 'password123',
        ]);
        self::assertSame(500, $error->getStatusCode());
        $this->assertEachSeesOnlyItsOwn();

        $error = $this->kernelRequest('POST', '/api/v1/items', [], $this->cookies['a'], ['title' => "x\xff"]);
        self::assertSame(500, $error->getStatusCode());
        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/items')->getStatusCode());
        $this->assertEachSeesOnlyItsOwn();

        // Writing works again, in the right organization.
        $written = $this->jsonRequest('POST', '/api/v1/items', [], $this->cookies['b'], ['title' => 'After']);
        self::assertSame(201, $written->getStatusCode(), (string) $written->getContent());
        self::assertSame(
            $this->organizations['b'],
            PostgreSqlFixtures::connection()->fetchOne("SELECT organization_id FROM items WHERE title = 'After'"),
        );
    }

    public function testAChangeAndItsAuditEntryAreSavedTogether(): void
    {
        $created = $this->jsonRequest('POST', '/api/v1/items', [], $this->cookies['a'], ['title' => 'New']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $admin = PostgreSqlFixtures::connection();
        self::assertSame(
            [['action' => 'api.items.create', 'organization_id' => $this->organizations['a']]],
            $admin->fetchAllAssociative('SELECT action, organization_id FROM audit_logs'),
        );

        // The audit log refuses the entry: the item must not stay.
        $admin->executeStatement("ALTER TABLE audit_logs ADD CONSTRAINT refuse CHECK (action <> 'api.items.create') NOT VALID");
        try {
            $refused = $this->jsonRequest('POST', '/api/v1/items', [], $this->cookies['a'], ['title' => 'Unaudited']);
        } finally {
            $admin->executeStatement('ALTER TABLE audit_logs DROP CONSTRAINT refuse');
        }
        self::assertSame(500, $refused->getStatusCode());
        self::assertSame(0, (int) $admin->fetchOne("SELECT COUNT(*) FROM items WHERE title = 'Unaudited'"));
    }

    public function testEventsOfTwoOrganizationsInARowDoNotLeak(): void
    {
        $fixtures = $this->entityManager();
        foreach (['a', 'b', null] as $slug) {
            $fixtures->persist(new OutboxEvent(
                'user.registered',
                ['email' => ($slug ?? 'none') . '@example.test', 'name' => 'x'],
                organizationId: $slug === null ? null : $this->organizations[$slug],
            ));
            $fixtures->flush();
        }

        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $em = $container->get(EntityManagerInterface::class);
        $context = $container->get(TenantContext::class);
        $mailer = new InspectingMailer($em, $context);
        $publisher = new OutboxPublisher(
            $em,
            $mailer,
            new NullLogger(),
            $container->get(OrganizationScope::class),
            $context,
            $container->get(CrossOrganizationAccess::class),
        );
        // The event of a fails with a database error, on the connection that b uses next.
        $mailer->failFor = 'a@example.test';
        for ($events = 0; $events < 3; ++$events) {
            self::assertTrue($publisher->publishOne());
            self::assertNull($context->getOrganizationId());
            self::assertSame([], $this->visibleItems($em));
        }
        self::assertFalse($publisher->publishOne());

        self::assertEquals([
            'a@example.test' => [$this->organizations['a'], ['Item of a']],
            'b@example.test' => [$this->organizations['b'], ['Item of b']],
            'none@example.test' => [null, []],
        ], $mailer->seen);
        $admin = PostgreSqlFixtures::connection();
        self::assertEqualsCanonicalizing(
            ['pending', 'published', 'published'],
            $admin->fetchFirstColumn('SELECT status FROM outbox_events'),
        );
        self::assertEqualsCanonicalizing(
            [$this->organizations['a'], $this->organizations['b'], null],
            $admin->fetchFirstColumn("SELECT organization_id FROM audit_logs WHERE action = 'cross_organization.outbox_dispatch'"),
        );
    }

    public function testJobsOfTwoOrganizationsInARowDoNotLeak(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $em = $container->get(EntityManagerInterface::class);
        $context = $container->get(TenantContext::class);
        $directory = sys_get_temp_dir() . '/libok-jobs-' . bin2hex(random_bytes(6));
        $queue = new FilesystemJobQueue($directory, $context);
        $seen = [];
        $handler = new class (function () use (&$seen, $em): void {
            $seen[] = $this->visibleItems($em);
        }) implements JobHandlerInterface {
            public function __construct(private readonly \Closure $work)
            {
            }

            public function type(): string
            {
                return 'inspect';
            }

            public function handle(array $payload): void
            {
                ($this->work)();
            }
        };
        $worker = new JobWorker($queue, [$handler], new NullLogger(), $container->get(OrganizationScope::class));
        foreach (['a', 'b', null] as $slug) {
            $queue->dispatch('inspect', [], organizationId: $slug === null ? null : $this->organizations[$slug]);
            self::assertTrue($worker->runOne());
            self::assertNull($context->getOrganizationId());
        }

        self::assertSame([['Item of a'], ['Item of b'], []], $seen);
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($directory);
    }

    public function testAnAccountUsedElsewhereIsStillDetectedAndAudited(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $em = $container->get(EntityManagerInterface::class);
        $access = $container->get(CrossOrganizationAccess::class);
        $userB = (string) PostgreSqlFixtures::connection()->fetchOne("SELECT id FROM users WHERE email = 'b@example.test'");
        $used = $container->get(OrganizationScope::class)->run(
            $this->organizations['a'],
            static fn (): bool => $em->wrapInTransaction(static fn (): bool => $access->accountIsUsedElsewhere($userB, 'none')),
        );

        self::assertTrue($used);
        self::assertSame(
            [['organization_id' => $this->organizations['a'], 'object_id' => $userB]],
            PostgreSqlFixtures::connection()->fetchAllAssociative(
                "SELECT organization_id, object_id FROM audit_logs WHERE action = 'cross_organization.account_usage'"
            ),
        );
    }

    public function testARefusedCrossOrganizationCheckIsStillAudited(): void
    {
        $this->addMembership($this->organizations['a'], 'b@example.test', MembershipRole::MEMBER, false);
        $admin = PostgreSqlFixtures::connection();
        $userB = (string) $admin->fetchOne("SELECT id FROM users WHERE email = 'b@example.test'");
        $response = $this->jsonRequest('PATCH', '/api/v1/users/' . $userB, [], $this->cookies['a'], ['name' => 'Taken']);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('b', $admin->fetchOne('SELECT name FROM users WHERE id = ?', [$userB]));
        self::assertSame(
            [['action' => 'cross_organization.account_usage', 'organization_id' => $this->organizations['a']]],
            $admin->fetchAllAssociative('SELECT action, organization_id FROM audit_logs'),
        );
    }

    public function testUnusualButValidRequestsAreAudited(): void
    {
        $created = $this->kernelRequest(
            'POST',
            '/api/v1/items',
            ['X-Request-ID' => str_repeat('r', 128), 'User-Agent' => "agent \xe9"],
            $this->cookies['a'],
            ['title' => 'Unusual', 'note' => "caf\xe9"],
        );
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $audit = PostgreSqlFixtures::connection()->fetchAssociative('SELECT request_id, payload FROM audit_logs');
        self::assertIsArray($audit);
        self::assertSame(str_repeat('r', 128), $audit['request_id']);
        self::assertSame("caf\u{fffd}", $this->decode((string) $audit['payload'])['note']);
    }

    public function testWorkThatLeavesATransactionOpenIsNotReportedAsDone(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $em = $container->get(EntityManagerInterface::class);
        $middleware = $container->get(TransactionMiddleware::class);
        try {
            $middleware->process(new Request(), static function () use ($em): Response {
                $em->beginTransaction();

                return new Response('', 201);
            });
            self::fail('The open transaction was not noticed.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('left a transaction open', $error->getMessage());
        }
        self::assertFalse($em->getConnection()->isTransactionActive());

        $this->expectException(\LogicException::class);
        $container->get(OrganizationScope::class)->run(null, $em->beginTransaction(...));
    }

    public function testARefusedRequestSavesOnlyTheAuditEntry(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $em = $container->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'a@example.test']);
        self::assertInstanceOf(User::class, $user);
        $context = $container->get(TenantContext::class);
        $access = $container->get(CrossOrganizationAccess::class);
        $container->get(TransactionMiddleware::class)->process(
            new Request(),
            function () use ($context, $access, $user): Response {
                $context->resolveForJob($this->organizations['a']);
                $access->accountIsUsedElsewhere($user->getId(), $this->organizations['a']);
                $user->setName('Changed in memory only');

                return new Response('', 403);
            },
        );

        $admin = PostgreSqlFixtures::connection();
        self::assertSame('a', $admin->fetchOne("SELECT name FROM users WHERE email = 'a@example.test'"));
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM audit_logs'));
    }

    public function testAnEventWhoseWorkLeavesATransactionOpenIsRetried(): void
    {
        $fixtures = $this->entityManager();
        $fixtures->persist(new OutboxEvent('user.registered', ['email' => 'e@example.test', 'name' => 'x']));
        $fixtures->flush();
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $context = $container->get(TenantContext::class);
        $mailer = new InspectingMailer($container->get(EntityManagerInterface::class), $context);
        $mailer->leaveOpen = true;
        $publisher = new OutboxPublisher(
            $container->get(EntityManagerInterface::class),
            $mailer,
            new NullLogger(),
            $container->get(OrganizationScope::class),
            $context,
            $container->get(CrossOrganizationAccess::class),
        );

        self::assertTrue($publisher->publishOne());
        $event = PostgreSqlFixtures::connection()->fetchAssociative('SELECT status, last_error FROM outbox_events');
        self::assertIsArray($event);
        self::assertSame('pending', $event['status']);
        self::assertStringContainsString('left a transaction open', (string) $event['last_error']);
    }

    public function testAnEventWithAnEmptyOrganizationDoesNotStopTheWorker(): void
    {
        $fixtures = $this->entityManager();
        $fixtures->persist(new OutboxEvent('user.registered', ['email' => 'e@example.test', 'name' => 'x'], organizationId: ''));
        $fixtures->flush();
        $container = require dirname(__DIR__, 2) . '/config/services.php';

        self::assertTrue($container->get(OutboxPublisher::class)->publishOne());
        self::assertSame('published', PostgreSqlFixtures::connection()->fetchOne('SELECT status FROM outbox_events'));
    }

    private function assertEachSeesOnlyItsOwn(): void
    {
        foreach (['a', 'b'] as $slug) {
            $response = $this->jsonRequest('GET', '/api/v1/items', [], $this->cookies[$slug]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $titles = array_column($this->decode((string) $response->getContent())['data'], 'title');
            self::assertSame(['Item of ' . $slug], $titles);
        }
    }

    /** @return list<string> Raw SQL: the PHP filter does not apply. */
    private function visibleItems(EntityManagerInterface $em): array
    {
        /** @var list<string> */
        return $em->getConnection()->transactional(
            static fn (): array => $em->getConnection()->fetchFirstColumn('SELECT title FROM items')
        );
    }
}
