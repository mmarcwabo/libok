<?php

declare(strict_types=1);

namespace Tests\Framework;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Enums\MembershipStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestSession;

/**
 * Organizations "a" and "b" each have an owner, an admin, a manager and a member.
 */
final class UsersTenancyHttpTest extends KernelTestCase
{
    /** @var array<string, string> e.g. "a-owner" => user id */
    private array $ids = [];

    /** @var array<string, string> */
    private array $organizations = [];

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = $this->ensureSchema();
        foreach (['a', 'b'] as $slug) {
            $organization = new Organization('Org ' . $slug, $slug);
            $entityManager->persist($organization);
            $this->organizations[$slug] = $organization->getId();
            foreach (MembershipRole::cases() as $role) {
                $name = $slug . '-' . $role->value;
                $user = new User($name, $name . '@example.test', 'unused');
                $entityManager->persist($user);
                $membership = new OrganizationMembership($organization, $user, $role);
                $membership->setDefault(true);
                $entityManager->persist($membership);
                $this->ids[$name] = $user->getId();
            }
        }
        $platform = new User('platform', 'platform@example.test', 'unused', [User::ROLE_SUPER_ADMIN]);
        $entityManager->persist($platform);
        $this->ids['platform'] = $platform->getId();
        $entityManager->flush();
        $entityManager->clear();
    }

    #[DataProvider('administrators')]
    public function testListContainsOnlyTheCurrentOrganization(string $actor): void
    {
        $payload = $this->data($this->send($actor, 'GET', '/users?sort=email:asc'), 200);

        self::assertSame(
            ['a-admin@example.test', 'a-manager@example.test', 'a-member@example.test', 'a-owner@example.test'],
            array_column($payload, 'email'),
        );
        self::assertSame(['admin', 'manager', 'member', 'owner'], array_column($payload, 'organization_role'));
    }

    /** @return iterable<string, array{string}> */
    public static function administrators(): iterable
    {
        yield 'owner' => ['a-owner'];
        yield 'admin' => ['a-admin'];
        yield 'manager' => ['a-manager'];
    }

    public function testPaginationTotalCountsOnlyTheCurrentOrganization(): void
    {
        $response = $this->send('a-owner', 'GET', '/users?per_page=1');
        $payload = $this->decode((string) $response->getContent());

        self::assertCount(1, $payload['data']);
        self::assertSame(4, $payload['pagination']['total']);
    }

    public function testMemberHasNoAccess(): void
    {
        $target = '/users/' . $this->ids['a-member'];
        foreach ([['GET', '/users'], ['POST', '/users'], ['GET', $target], ['PATCH', $target], ['DELETE', $target]] as [$method, $uri]) {
            self::assertSame(403, $this->send('a-member', $method, $uri)->getStatusCode(), $method . ' ' . $uri);
        }
    }

    public function testGlobalRoleGivesNoOrganizationAuthority(): void
    {
        $this->setPlatformRoles('a-member', [User::ROLE_ADMIN, User::ROLE_MANAGER]);

        self::assertSame(403, $this->send('a-member', 'GET', '/users')->getStatusCode());
    }

    public function testCannotSelectAnOrganizationWithoutMembership(): void
    {
        $response = $this->send('a-owner', 'GET', '/users', null, 'b');

        self::assertSame(403, $response->getStatusCode());
    }

    #[DataProvider('administrators')]
    public function testUserOfAnotherOrganizationLooksLikeAnUnknownId(string $actor): void
    {
        $foreign = '/users/' . $this->ids['b-member'];
        $unknown = '/users/' . Uuid::uuid4()->toString();
        $bodies = ['GET' => null, 'PATCH' => ['name' => 'Hijacked', 'email' => 'x@example.test'], 'DELETE' => null];

        foreach ($bodies as $method => $body) {
            $foreignResponse = $this->send($actor, $method, $foreign, $body);
            $unknownResponse = $this->send($actor, $method, $unknown, $body);
            self::assertSame(404, $foreignResponse->getStatusCode(), $method);
            self::assertSame(404, $unknownResponse->getStatusCode(), $method);
            self::assertSame($unknownResponse->getContent(), $foreignResponse->getContent(), $method);
        }

        $intact = $this->data($this->send('b-owner', 'GET', $foreign), 200);
        self::assertSame('b-member', $intact['name']);
    }

    #[DataProvider('ranks')]
    public function testRankDecidesWhoCanBeCreatedChangedAndRemoved(string $actor, string $role, bool $allowed): void
    {
        $created = $this->send('a-' . $actor, 'POST', '/users', $this->newUser(['role' => $role]));
        self::assertSame($allowed ? 201 : 403, $created->getStatusCode(), (string) $created->getContent());
        self::assertSame($allowed, $this->findUser('new@example.test') !== null);
        if ($allowed) {
            self::assertSame($role, $this->data($created, 201)['organization_role']);
        }

        if ($actor === $role) {
            // A second holder of the role, so the refusal is about rank and not about oneself.
            $this->addPeer($role);
        }
        $target = '/users/' . $this->ids[$actor === $role ? 'a-peer' : 'a-' . $role];
        $updated = $this->send('a-' . $actor, 'PATCH', $target, ['name' => 'Renamed']);
        self::assertSame($allowed ? 200 : 403, $updated->getStatusCode(), (string) $updated->getContent());
        $deleted = $this->send('a-' . $actor, 'DELETE', $target);
        self::assertSame($allowed ? 204 : 403, $deleted->getStatusCode(), (string) $deleted->getContent());
        self::assertSame($allowed ? 404 : 200, $this->send('a-owner', 'GET', $target)->getStatusCode());
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function ranks(): iterable
    {
        $order = ['owner', 'admin', 'manager', 'member'];
        foreach (['owner', 'admin', 'manager'] as $actorRank => $actor) {
            foreach ($order as $targetRank => $target) {
                yield $actor . ' on ' . $target => [$actor, $target, $targetRank > $actorRank];
            }
        }
    }

    public function testNobodyRaisesARoleToTheirOwnRank(): void
    {
        $member = '/users/' . $this->ids['a-member'];

        self::assertSame(403, $this->send('a-manager', 'PATCH', $member, ['role' => 'manager'])->getStatusCode());
        self::assertSame(403, $this->send('a-manager', 'PATCH', '/users/' . $this->ids['a-manager'], ['role' => 'owner'])->getStatusCode());
        self::assertSame('member', $this->data($this->send('a-owner', 'GET', $member), 200)['organization_role']);

        $promoted = $this->data($this->send('a-owner', 'PATCH', $member, ['role' => 'manager']), 200);
        self::assertSame('manager', $promoted['organization_role']);
        self::assertSame('a-member', $promoted['name']);
    }

    #[DataProvider('administrators')]
    public function testOnlyAPlatformAdministratorGivesAPlatformRole(string $actor): void
    {
        foreach ([User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, User::ROLE_MANAGER] as $platformRole) {
            $response = $this->send($actor, 'POST', '/users', $this->newUser(['roles' => [$platformRole]]));
            self::assertSame(403, $response->getStatusCode(), $platformRole);
            self::assertNull($this->findUser('new@example.test'), $platformRole);
        }

        $member = '/users/' . $this->ids['a-member'];
        $patched = $this->send($actor, 'PATCH', $member, ['name' => 'Changed', 'roles' => [User::ROLE_SUPER_ADMIN]]);
        self::assertSame(403, $patched->getStatusCode());
        $intact = $this->data($this->send('a-owner', 'GET', $member), 200);
        self::assertSame('a-member', $intact['name']);
        self::assertSame([User::ROLE_MEMBER], $intact['roles']);
    }

    public function testPlatformAdministratorIsProtectedFromOrganizationAdministrators(): void
    {
        $this->addMembership($this->organizations['a'], 'platform@example.test', MembershipRole::MEMBER);
        $target = '/users/' . $this->ids['platform'];

        self::assertSame(403, $this->send('a-owner', 'PATCH', $target, ['email' => 'taken@example.test'])->getStatusCode());
        self::assertSame(403, $this->send('a-owner', 'DELETE', $target)->getStatusCode());
    }

    public function testRemovalEndsTheMembershipAndKeepsTheAccount(): void
    {
        $this->addMembership($this->organizations['b'], 'a-member@example.test', MembershipRole::MEMBER, false);
        $target = '/users/' . $this->ids['a-member'];

        self::assertSame(204, $this->send('a-owner', 'DELETE', $target)->getStatusCode());

        self::assertInstanceOf(User::class, $this->findUser('a-member@example.test'));
        $membership = $this->entityManager()->getRepository(OrganizationMembership::class)->findOneBy([
            'organization' => $this->organizations['a'],
            'user' => $this->ids['a-member'],
        ]);
        self::assertInstanceOf(OrganizationMembership::class, $membership);
        self::assertSame(MembershipStatus::REMOVED, $membership->getStatus());
        self::assertSame(404, $this->send('a-owner', 'GET', $target)->getStatusCode());
        self::assertSame(404, $this->send('a-owner', 'DELETE', $target)->getStatusCode());
        self::assertSame(403, $this->send('a-member', 'GET', '/items', null, 'a')->getStatusCode());
        self::assertSame(200, $this->send('a-member', 'GET', '/items', null, 'b')->getStatusCode());
        self::assertSame(200, $this->send('b-owner', 'GET', $target)->getStatusCode());
    }

    public function testAccountSharedWithAnotherOrganizationCannotBeEditedButItsRoleCan(): void
    {
        $this->addMembership($this->organizations['a'], 'b-owner@example.test', MembershipRole::MEMBER, false);
        $target = '/users/' . $this->ids['b-owner'];

        self::assertSame(403, $this->send('a-owner', 'PATCH', $target, ['email' => 'taken@example.test'])->getStatusCode());
        $promoted = $this->send('a-owner', 'PATCH', $target, [
            'name' => 'b-owner',
            'email' => 'b-owner@example.test',
            'role' => 'manager',
        ]);
        self::assertSame('manager', $this->data($promoted, 200)['organization_role']);
        self::assertSame('owner', $this->data($this->send('b-admin', 'GET', $target), 200)['organization_role']);
    }

    public function testInvalidInputIsRejectedWithoutLeavingAnAccount(): void
    {
        self::assertSame(400, $this->send('a-owner', 'POST', '/users', $this->newUser(['role' => 'emperor']))->getStatusCode());
        self::assertSame(400, $this->send('a-owner', 'POST', '/users', $this->newUser(['name' => '']))->getStatusCode());
        foreach (['name', 'email', 'password'] as $field) {
            self::assertSame(400, $this->send('a-owner', 'POST', '/users', $this->newUser([$field => ['x']]))->getStatusCode(), $field);
        }
        self::assertSame(400, $this->send('a-owner', 'PATCH', '/users/' . $this->ids['a-member'], ['name' => ['x']])->getStatusCode());
        self::assertSame(409, $this->send('a-owner', 'POST', '/users', $this->newUser(['email' => 'b-owner@example.test']))->getStatusCode());
        self::assertNull($this->findUser('new@example.test'));
        self::assertSame(201, $this->send('a-owner', 'POST', '/users', $this->newUser())->getStatusCode());
    }

    public function testPlatformAdministratorActsInANamedOrganization(): void
    {
        $list = $this->data($this->send('platform', 'GET', '/users', null, 'b'), 200);
        self::assertCount(4, $list);

        $owner = $this->send('platform', 'POST', '/users', $this->newUser(['role' => 'owner']), 'b');
        self::assertSame('owner', $this->data($owner, 201)['organization_role']);
        self::assertSame(404, $this->send('platform', 'GET', '/users/' . $this->ids['a-owner'], null, 'b')->getStatusCode());
        self::assertSame(204, $this->send('platform', 'DELETE', '/users/' . $this->ids['b-owner'], null, 'b')->getStatusCode());
        self::assertInstanceOf(User::class, $this->findUser('b-owner@example.test'));
        self::assertSame(404, $this->send('platform', 'GET', '/users', null, 'nowhere')->getStatusCode());
    }

    public function testPlatformAdministratorWithoutAnOrganizationWorksOnAllAccounts(): void
    {
        $response = $this->send('platform', 'GET', '/users');
        self::assertSame(9, $this->decode((string) $response->getContent())['pagination']['total']);

        $created = $this->send('platform', 'POST', '/users', $this->newUser(['roles' => [User::ROLE_SUPER_ADMIN]]));
        self::assertSame([User::ROLE_SUPER_ADMIN], $this->data($created, 201)['roles']);
        self::assertSame(400, $this->send('platform', 'POST', '/users', $this->newUser(['role' => 'owner']))->getStatusCode());
        self::assertSame(204, $this->send('platform', 'DELETE', '/users/' . $this->ids['b-member'])->getStatusCode());
        self::assertNull($this->findUser('b-member@example.test'));
    }

    public function testHtmlUserScreensAreForPlatformAdministratorsOnly(): void
    {
        $screens = [
            ['GET', '/'], ['GET', '/users'], ['GET', '/users/create'], ['POST', '/users'],
            ['GET', '/users/edit'], ['POST', '/users/update'], ['POST', '/users/delete'],
        ];
        // Opened here, otherwise SessionMiddleware opens it and replaces the prepared content.
        session_start();
        try {
            foreach ($screens as [$method, $uri]) {
                $_SESSION = ['user_id' => $this->ids['a-owner'], 'user_name' => 'a-owner', 'session_id' => TestSession::open($this->entityManager()->getConnection(), $this->ids['a-owner'])];
                $response = $this->kernelRequest($method, $uri, [], [], ['id' => $this->ids['b-member']]);
                self::assertSame(403, $response->getStatusCode(), $method . ' ' . $uri);
                self::assertStringNotContainsString('b-member', (string) $response->getContent());
            }
            self::assertInstanceOf(User::class, $this->findUser('b-member@example.test'));

            $_SESSION = ['user_id' => $this->ids['platform'], 'user_name' => 'platform', 'session_id' => TestSession::open($this->entityManager()->getConnection(), $this->ids['platform'])];
            $allowed = $this->kernelRequest('GET', '/users');
            self::assertSame(200, $allowed->getStatusCode());
            self::assertStringContainsString('b-member@example.test', (string) $allowed->getContent());

            $_SESSION = [];
            self::assertSame(302, $this->kernelRequest('GET', '/users')->getStatusCode());
        } finally {
            session_destroy();
            $_SESSION = [];
        }
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function send(string $actor, string $method, string $path, ?array $json = null, string $organization = ''): Response
    {
        $token = $this->accessToken($this->ids[$actor], []);

        return $this->jsonRequest(
            $method,
            '/api/v1' . $path,
            $organization === '' ? [] : ['X-Organization' => $organization],
            ['access_token' => $token],
            $json,
        );
    }

    /** @return array<mixed> */
    private function data(Response $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode((string) $response->getContent())['data'];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function newUser(array $overrides = []): array
    {
        return $overrides + ['name' => 'New', 'email' => 'new@example.test', 'password' => 'password123'];
    }

    private function findUser(string $email): ?User
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    /** @param list<string> $roles */
    private function setPlatformRoles(string $name, array $roles): void
    {
        $entityManager = $this->entityManager();
        $user = $entityManager->find(User::class, $this->ids[$name]);
        self::assertInstanceOf(User::class, $user);
        $user->setRoles($roles);
        $entityManager->flush();
    }

    private function addPeer(string $role): void
    {
        $entityManager = $this->entityManager();
        $peer = new User('a-peer', 'a-peer@example.test', 'unused');
        $entityManager->persist($peer);
        $entityManager->flush();
        $this->ids['a-peer'] = $peer->getId();
        $this->addMembership($this->organizations['a'], 'a-peer@example.test', MembershipRole::from($role));
    }
}
