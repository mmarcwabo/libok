<?php

declare(strict_types=1);

namespace Tests\Framework;

use Libok\Application\Authorization\PermissionCatalog;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Infrastructure\Services\JwtService;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Organizations "a" and "b" each have an owner, an admin, a manager and a member.
 */
final class RolesHttpTest extends KernelTestCase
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
                $entityManager->persist(new OrganizationMembership($organization, $user, $role));
                $this->ids[$name] = $user->getId();
            }
        }
        $platform = new User('platform', 'platform@example.test', 'unused', [User::ROLE_SUPER_ADMIN]);
        $entityManager->persist($platform);
        $this->ids['platform'] = $platform->getId();
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testBuiltInRolesKeepTheAccessTheyHad(): void
    {
        $expected = ['owner' => true, 'admin' => true, 'manager' => true, 'member' => false];
        foreach ($expected as $role => $managesUsers) {
            self::assertSame(201, $this->send('a-' . $role, 'POST', '/items', ['title' => $role])->getStatusCode(), $role);
            self::assertSame($managesUsers ? 200 : 403, $this->send('a-' . $role, 'GET', '/users')->getStatusCode(), $role);
        }
        self::assertSame(403, $this->send('a-manager', 'POST', '/roles', ['name' => 'X'])->getStatusCode());
        self::assertSame(403, $this->send('a-member', 'GET', '/roles')->getStatusCode());
    }

    public function testACustomRoleGivesExactlyItsPermissions(): void
    {
        $role = $this->createRole('a-admin', ['name' => 'Reader', 'level' => 'manager', 'permissions' => ['items.read', 'users.read']]);
        $item = '/items/' . $this->data($this->send('a-owner', 'POST', '/items', ['title' => 'x']), 201)['id'];
        $assigned = $this->data($this->send('a-admin', 'PATCH', '/users/' . $this->ids['a-member'], ['role_id' => $role]), 200);
        self::assertSame(['manager', $role], [$assigned['organization_role'], $assigned['organization_role_id']]);

        foreach ([['GET', '/items'], ['GET', $item], ['GET', '/users']] as [$method, $uri]) {
            self::assertSame(200, $this->send('a-member', $method, $uri)->getStatusCode(), $method . ' ' . $uri);
        }
        // The level "manager" gives none of the permissions of the built-in manager.
        $target = '/users/' . $this->ids['a-member'];
        foreach ([
            ['POST', '/items'], ['PATCH', $item], ['DELETE', $item], ['POST', '/uploads'],
            ['POST', '/users'], ['PATCH', $target], ['DELETE', $target],
            ['GET', '/roles'], ['GET', '/permissions'], ['POST', '/roles'], ['PATCH', '/roles/' . $role], ['DELETE', '/roles/' . $role],
        ] as [$method, $uri]) {
            self::assertSame(403, $this->send('a-member', $method, $uri, ['title' => 'x'])->getStatusCode(), $method . ' ' . $uri);
        }
        self::assertSame(
            ['items.read', 'users.read'],
            $this->data($this->send('a-member', 'GET', '/me/permissions'), 200)['permissions'],
        );
    }

    public function testRemovingAPermissionWorksAtOnce(): void
    {
        $role = $this->createRole('a-owner', ['name' => 'Clerk', 'permissions' => ['items.read', 'items.create']]);
        $this->assign('a-member', $role);
        self::assertSame(201, $this->send('a-member', 'POST', '/items', ['title' => 'x'])->getStatusCode());

        $changed = $this->data($this->send('a-owner', 'PATCH', '/roles/' . $role, ['permissions' => ['items.read']]), 200);
        self::assertSame(['Clerk', ['items.read']], [$changed['name'], $changed['permissions']]);
        self::assertSame(403, $this->send('a-member', 'POST', '/items', ['title' => 'x'])->getStatusCode());
        self::assertSame(200, $this->send('a-member', 'GET', '/items')->getStatusCode());
    }

    public function testNobodyGivesAPermissionTheyDoNotHave(): void
    {
        $limited = $this->createRole('a-owner', [
            'name' => 'Limited admin',
            'level' => 'admin',
            'permissions' => ['items.read', 'roles.read', 'roles.manage', 'roles.assign', 'users.read', 'users.create', 'users.update'],
        ]);
        $strong = $this->createRole('a-owner', ['name' => 'Strong', 'permissions' => ['items.read', 'items.delete']]);
        $this->assign('a-admin', $limited);
        $member = '/users/' . $this->ids['a-member'];

        // By creating, changing or assigning a role, built-in or not.
        self::assertSame(403, $this->send('a-admin', 'POST', '/roles', ['name' => 'N', 'permissions' => ['items.delete']])->getStatusCode());
        $own = $this->createRole('a-admin', ['name' => 'Own', 'permissions' => ['items.read']]);
        self::assertSame(403, $this->send('a-admin', 'PATCH', '/roles/' . $own, ['permissions' => ['items.read', 'items.delete']])->getStatusCode());
        self::assertSame(403, $this->send('a-admin', 'PATCH', $member, ['role_id' => $strong])->getStatusCode());
        self::assertSame(403, $this->send('a-admin', 'PATCH', $member, ['role' => 'manager'])->getStatusCode());
        self::assertSame(403, $this->send('a-admin', 'POST', '/users', $this->newUser())->getStatusCode());
        self::assertSame(403, $this->send('a-admin', 'POST', '/users', $this->newUser(['role_id' => $strong]))->getStatusCode());

        self::assertSame(200, $this->send('a-admin', 'PATCH', $member, ['role_id' => $own])->getStatusCode());
        self::assertSame(201, $this->send('a-admin', 'POST', '/users', $this->newUser(['role_id' => $own]))->getStatusCode());
        // Renaming a role or taking from it gives nothing.
        self::assertSame(200, $this->send('a-admin', 'PATCH', '/roles/' . $strong, ['name' => 'Renamed'])->getStatusCode());
        self::assertSame(200, $this->send('a-admin', 'PATCH', '/roles/' . $strong, ['permissions' => ['items.delete']])->getStatusCode());
    }

    public function testNobodyTouchesARoleOfTheirLevelOrTheirOwn(): void
    {
        $permissions = ['roles.read', 'roles.manage', 'roles.assign', 'users.read', 'users.update'];
        $own = $this->createRole('a-owner', ['name' => 'Own', 'level' => 'manager', 'permissions' => $permissions]);
        $peer = $this->createRole('a-owner', ['name' => 'Peer', 'level' => 'manager', 'permissions' => ['users.read']]);
        $higher = $this->createRole('a-owner', ['name' => 'Higher', 'level' => 'admin', 'permissions' => ['users.read']]);
        $this->assign('a-manager', $own);

        foreach ([$own, $peer, $higher] as $role) {
            self::assertSame(403, $this->send('a-manager', 'PATCH', '/roles/' . $role, ['name' => 'Mine'])->getStatusCode());
            self::assertSame(403, $this->send('a-manager', 'DELETE', '/roles/' . $role)->getStatusCode());
            self::assertSame(403, $this->send('a-manager', 'PATCH', '/users/' . $this->ids['a-member'], ['role_id' => $role])->getStatusCode());
        }
        foreach (['manager', 'admin'] as $level) {
            self::assertSame(403, $this->send('a-manager', 'POST', '/roles', ['name' => 'New', 'level' => $level])->getStatusCode());
        }
        $lower = $this->createRole('a-manager', ['name' => 'Lower', 'permissions' => ['users.read']]);
        foreach ([['role_id' => $lower], ['role' => 'member'], ['role' => 'owner'], ['role_id' => $higher]] as $change) {
            self::assertSame(403, $this->send('a-manager', 'PATCH', '/users/' . $this->ids['a-manager'], $change)->getStatusCode());
        }
        self::assertSame(200, $this->send('a-manager', 'PATCH', '/users/' . $this->ids['a-member'], ['role_id' => $lower])->getStatusCode());
    }

    public function testChoosingARoleIsARightOfItsOwn(): void
    {
        $catalog = $this->permissions();
        $role = $this->createRole('a-owner', [
            'name' => 'No roles',
            'level' => 'admin',
            'permissions' => array_values(array_diff($catalog, ['roles.assign'])),
        ]);
        $this->assign('a-admin', $role);
        $member = '/users/' . $this->ids['a-member'];

        self::assertSame(403, $this->send('a-admin', 'PATCH', $member, ['role' => 'member'])->getStatusCode());
        self::assertSame(403, $this->send('a-admin', 'POST', '/users', $this->newUser(['role' => 'member']))->getStatusCode());
        self::assertSame(200, $this->send('a-admin', 'PATCH', $member, ['name' => 'Renamed'])->getStatusCode());
        self::assertSame('member', $this->data($this->send('a-admin', 'POST', '/users', $this->newUser()), 201)['organization_role']);
    }

    #[DataProvider('actorsOfA')]
    public function testARoleOfAnotherOrganizationLooksLikeAnUnknownId(string $actor): void
    {
        $foreign = $this->createRole('b-owner', ['name' => 'Foreign', 'permissions' => ['items.read']]);
        $bodies = ['GET' => null, 'PATCH' => ['name' => 'Taken', 'permissions' => []], 'DELETE' => null];
        foreach ($bodies as $method => $body) {
            $response = $this->send($actor, $method, '/roles/' . $foreign, $body, 'a');
            $unknown = $this->send($actor, $method, '/roles/' . Uuid::uuid4()->toString(), $body, 'a');
            self::assertSame(404, $response->getStatusCode(), $method);
            self::assertSame($unknown->getContent(), $response->getContent(), $method);
        }
        self::assertSame(400, $this->send($actor, 'PATCH', '/users/' . $this->ids['a-member'], ['role_id' => $foreign], 'a')->getStatusCode());
        self::assertSame(400, $this->send($actor, 'POST', '/users', $this->newUser(['role_id' => $foreign]), 'a')->getStatusCode());
        self::assertNotContains('Foreign', array_column($this->data($this->send($actor, 'GET', '/roles', null, 'a'), 200), 'name'));
        self::assertSame('Foreign', $this->data($this->send('b-owner', 'GET', '/roles/' . $foreign), 200)['name']);
    }

    /** @return iterable<string, array{string}> */
    public static function actorsOfA(): iterable
    {
        yield 'owner' => ['a-owner'];
        yield 'platform administrator acting in a' => ['platform'];
    }

    public function testPermissionsFollowTheOrganization(): void
    {
        $this->addMembership($this->organizations['b'], 'a-owner@example.test', MembershipRole::MEMBER, false);
        $role = $this->createRole('b-owner', ['name' => 'Nothing', 'permissions' => []]);
        $this->send('b-owner', 'PATCH', '/users/' . $this->ids['a-owner'], ['role_id' => $role]);

        $organizations = $this->data($this->send('a-owner', 'GET', '/me/organizations'), 200);
        self::assertSame([['a', 'owner', null], ['b', 'member', $role]], array_map(
            static fn (array $o): array => [$o['slug'], $o['organization_role'], $o['organization_role_id']],
            $organizations,
        ));
        self::assertSame(200, $this->send('a-owner', 'GET', '/items', null, 'a')->getStatusCode());
        self::assertSame(403, $this->send('a-owner', 'GET', '/items', null, 'b')->getStatusCode());
        self::assertSame([], $this->data($this->send('a-owner', 'GET', '/me/permissions', null, 'b'), 200)['permissions']);
        self::assertSame(['b'], array_column($this->data($this->send('b-member', 'GET', '/me/organizations'), 200), 'slug'));
    }

    public function testARoleInUseCannotBeDeletedUntilItsMembersLeave(): void
    {
        $role = $this->createRole('a-owner', ['name' => 'Used', 'level' => 'admin', 'permissions' => ['items.read']]);
        $this->assign('a-member', $role);
        self::assertSame(409, $this->send('a-owner', 'DELETE', '/roles/' . $role)->getStatusCode());

        self::assertSame(204, $this->send('a-owner', 'DELETE', '/users/' . $this->ids['a-member'])->getStatusCode());
        $ended = $this->entityManager()->getRepository(OrganizationMembership::class)->findOneBy(['user' => $this->ids['a-member']]);
        self::assertInstanceOf(OrganizationMembership::class, $ended);
        self::assertSame(MembershipRole::MEMBER, $ended->getRole());
        self::assertSame(204, $this->send('a-owner', 'DELETE', '/roles/' . $role)->getStatusCode());
        self::assertSame(404, $this->send('a-owner', 'GET', '/roles/' . $role)->getStatusCode());
    }

    public function testInvalidInputIsRejected(): void
    {
        $this->createRole('a-owner', ['name' => 'Taken']);
        foreach ([
            [409, ['name' => ' Taken ']],
            [400, ['name' => '']], [400, ['name' => str_repeat('x', 81)]], [400, ['name' => ['x']]], [400, ['name' => 'Owner']],
            [400, ['name' => "admin\0x"]], [400, ['name' => "\u{a0}admin"]], [400, ['name' => "ad\u{200b}min"]], [400, ['name' => "\u{200b}"]],
            [400, ['name' => 'N', 'level' => 'owner']], [400, ['name' => 'N', 'level' => 'emperor']], [400, ['name' => 'N', 'level' => ['x']]],
            [400, ['name' => 'N', 'permissions' => ['items.*']]], [400, ['name' => 'N', 'permissions' => ['*']]],
            [400, ['name' => 'N', 'permissions' => 'items.read']], [400, ['name' => 'N', 'permissions' => [['items.read']]]],
        ] as [$status, $body]) {
            // A platform administrator: no rank hides the validation.
            self::assertSame($status, $this->send('platform', 'POST', '/roles', $body, 'a')->getStatusCode(), (string) json_encode($body));
        }
        $role = $this->createRole('a-owner', ['name' => 'Fixed level']);
        self::assertSame(400, $this->send('a-owner', 'PATCH', '/roles/' . $role, ['level' => 'admin'])->getStatusCode());
        self::assertSame(400, $this->send('platform', 'PATCH', '/roles/' . $role, ['permissions' => ['items.*']], 'a')->getStatusCode());
        self::assertSame(409, $this->send('a-owner', 'PATCH', '/roles/' . $role, ['name' => 'Taken'])->getStatusCode());
        $member = '/users/' . $this->ids['a-member'];
        self::assertSame(400, $this->send('a-owner', 'PATCH', $member, ['role' => 'member', 'role_id' => $role])->getStatusCode());
        self::assertSame(400, $this->send('a-owner', 'PATCH', $member, ['role_id' => ['x']])->getStatusCode());
        // The same name is free in another organization.
        $this->createRole('b-owner', ['name' => 'Taken']);
    }

    public function testInvalidTextIsNotAServerError(): void
    {
        $member = '/users/' . $this->ids['a-member'];
        self::assertSame(404, $this->send('a-owner', 'GET', "/roles/\xFF")->getStatusCode());
        self::assertSame(404, $this->send('a-owner', 'GET', "/users/\xFF")->getStatusCode());
        self::assertSame(403, $this->send('a-owner', 'GET', '/roles', null, "\xFF")->getStatusCode());
        self::assertSame(404, $this->send('platform', 'GET', '/roles', null, "\xFF")->getStatusCode());
        // JSON cannot carry such bytes, a form can.
        $token = (new JwtService())->issueAccessToken($this->ids['a-owner'], [User::ROLE_MEMBER]);
        foreach (['role_id', 'name'] as $field) {
            $response = $this->kernelRequest('PATCH', '/api/v1' . $member, [], ['access_token' => $token], [$field => "\xFF"]);
            self::assertSame(400, $response->getStatusCode(), $field);
        }
    }

    public function testAPlatformAdministratorNamesTheOrganization(): void
    {
        self::assertSame(400, $this->send('platform', 'GET', '/roles')->getStatusCode());
        self::assertSame(400, $this->send('platform', 'POST', '/roles', ['name' => 'X'])->getStatusCode());
        self::assertSame(201, $this->send('platform', 'POST', '/roles', ['name' => 'X', 'level' => 'admin'], 'a')->getStatusCode());
        $own = $this->data($this->send('platform', 'GET', '/me/permissions'), 200);
        self::assertSame([null, true, $this->permissions()], [$own['organization_id'], $own['platform_administrator'], $own['permissions']]);
    }

    public function testAPermissionThatNoLongerExistsGivesNothing(): void
    {
        $entityManager = $this->entityManager();
        $role = new OrganizationRole($this->organizations['a'], 'Old', MembershipRole::MEMBER, ['removed.module', 'items.read']);
        $entityManager->persist($role);
        $entityManager->flush();
        $this->assign('a-member', $role->getId());

        self::assertSame(['items.read'], $this->data($this->send('a-member', 'GET', '/me/permissions'), 200)['permissions']);
        $renamed = $this->data($this->send('a-owner', 'PATCH', '/roles/' . $role->getId(), ['name' => 'Older']), 200);
        self::assertSame(['items.read'], $renamed['permissions']);
    }

    public function testRoleChangesAreAudited(): void
    {
        $role = $this->createRole('a-owner', ['name' => 'Audited', 'permissions' => ['items.read']]);
        $this->assign('a-member', $role);
        $logs = $this->entityManager()->getConnection()->fetchAllAssociative(
            'SELECT action, user_id, organization_id, payload FROM audit_logs ORDER BY action'
        );

        self::assertSame(['api.roles.create', 'api.users.update'], array_column($logs, 'action'));
        foreach ($logs as $log) {
            self::assertSame([$this->ids['a-owner'], $this->organizations['a']], [$log['user_id'], $log['organization_id']]);
        }
        self::assertSame(['items.read'], $this->decode((string) $logs[0]['payload'])['permissions']);
        self::assertSame($role, $this->decode((string) $logs[1]['payload'])['role_id']);
    }

    /** @param array<string, mixed> $body */
    private function createRole(string $actor, array $body): string
    {
        return $this->data($this->send($actor, 'POST', '/roles', $body), 201)['id'];
    }

    private function assign(string $name, string $role): void
    {
        $this->data($this->send($name[0] . '-owner', 'PATCH', '/users/' . $this->ids[$name], ['role_id' => $role]), 200);
    }

    /** @return list<string> */
    private function permissions(): array
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';

        return $container->get(PermissionCatalog::class)->all();
    }

    /** @param array<string, mixed>|null $json */
    private function send(string $actor, string $method, string $path, ?array $json = null, string $organization = ''): Response
    {
        $token = (new JwtService())->issueAccessToken($this->ids[$actor], [User::ROLE_MEMBER]);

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
}
