<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\InvitationMailerInterface;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Enums\OrganizationStatus;
use Libok\Infrastructure\Queue\OutboxPublisher;
use Libok\Infrastructure\Services\JwtService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordingInvitationMailer;

final class InvitationsHttpTest extends KernelTestCase
{
    private const NEW = 'new@example.test';
    private const PASSWORD = 'password123';

    /** @var array<string, string> e.g. "a-owner" => user id */
    private array $ids = [];

    /** @var array<string, string> */
    private array $organizations = [];

    private RecordingInvitationMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = new RecordingInvitationMailer();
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

    public function testSomeoneNewJoinsWithTheirOwnPassword(): void
    {
        $created = $this->data($this->send('a-manager', 'POST', '/invitations', ['email' => ' NEW@example.test ']), 201);
        self::assertSame([self::NEW, 'member', null], [$created['email'], $created['organization_role'], $created['sent_at']]);
        $this->work();
        self::assertSame([self::NEW, 'Org a'], [$this->mailer->sent[0]['to'], $this->mailer->sent[0]['organization']]);
        $token = $this->mailer->sent[0]['token'];

        $shown = $this->data($this->send(null, 'POST', '/invitations/lookup', ['token' => $token]), 200);
        self::assertSame(['Org a', self::NEW, false], [$shown['organization_name'], $shown['email'], $shown['account_exists']]);
        self::assertSame(400, $this->accept($token, ['name' => 'New', 'password' => 'short'])->getStatusCode());
        self::assertSame(400, $this->accept($token, ['password' => self::PASSWORD])->getStatusCode());

        $response = $this->accept($token, ['name' => 'New', 'password' => self::PASSWORD]);
        $accepted = $this->data($response, 200);
        self::assertSame([$this->organizations['a'], true], [$accepted['organization']['id'], $accepted['account_created']]);
        self::assertSame([], $this->cookiesFrom($response), 'The link must not sign anyone in.');
        $login = $this->jsonRequest('POST', '/api/v1/auth/login', [], [], ['email' => self::NEW, 'password' => self::PASSWORD]);
        self::assertSame(200, $login->getStatusCode());
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/items', [], $this->cookiesFrom($login))->getStatusCode());

        self::assertSame(404, $this->accept($token, ['name' => 'New', 'password' => self::PASSWORD])->getStatusCode(), 'Used twice.');
        self::assertSame([], $this->data($this->send('a-manager', 'GET', '/invitations'), 200));
    }

    public function testAnExistingAccountMustBeSignedInWithTheInvitedEmail(): void
    {
        $token = $this->invite('a-owner', ['email' => 'b-owner@example.test', 'role' => 'manager']);
        self::assertTrue($this->data($this->send(null, 'POST', '/invitations/lookup', ['token' => $token]), 200)['account_exists']);
        foreach ([null, 'b-admin', 'a-owner', 'platform'] as $other) {
            $response = $this->accept($token, ['name' => 'x', 'password' => self::PASSWORD], $other);
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('invitation.sign_in_required', $this->decode((string) $response->getContent())['code']);
        }
        self::assertNull($this->membership('a', 'b-owner'));

        self::assertFalse($this->data($this->accept($token, [], 'b-owner'), 200)['account_created']);
        self::assertSame(['manager', 'active', false], $this->membership('a', 'b-owner'));
        self::assertSame(['owner', 'active', true], $this->membership('b', 'b-owner'), 'The first organization stays the default one.');
        self::assertSame('b-owner', $this->entityManager()->find(User::class, $this->ids['b-owner'])?->getName());
        self::assertSame(200, $this->send('b-owner', 'GET', '/users', null, 'a')->getStatusCode());
    }

    public function testSomeoneSignedInCannotCreateAnotherAccount(): void
    {
        $token = $this->invite('a-owner', ['email' => self::NEW]);
        self::assertSame(403, $this->accept($token, ['name' => 'x', 'password' => self::PASSWORD], 'b-owner')->getStatusCode());
        self::assertNull($this->entityManager()->getRepository(User::class)->findOneBy(['email' => self::NEW]));
    }

    public function testSomeoneWhoLeftReturnsWithTheInvitedRoleOnly(): void
    {
        self::assertSame(204, $this->send('a-owner', 'DELETE', '/users/' . $this->ids['a-admin'])->getStatusCode());
        $token = $this->invite('a-manager', ['email' => 'a-admin@example.test']);
        $this->data($this->accept($token, [], 'a-admin'), 200);

        self::assertSame(['member', 'active', false], $this->membership('a', 'a-admin'));
        self::assertSame(403, $this->send('a-admin', 'GET', '/users')->getStatusCode());
    }

    public function testAnOlderLinkDoesNotUndoARemoval(): void
    {
        $token = $this->invite('a-owner', ['email' => self::NEW, 'role' => 'admin']);
        $new = $this->data($this->send('a-owner', 'POST', '/users', ['name' => 'New', 'email' => 'New@example.test', 'password' => self::PASSWORD]), 201)['id'];
        $this->ids['new'] = $new;
        self::assertSame([], $this->data($this->send('a-owner', 'GET', '/invitations'), 200));
        self::assertSame(404, $this->accept($token, [], 'new')->getStatusCode());

        // The email of a member becomes one that is invited, then the member is removed.
        $token = $this->invite('a-owner', ['email' => 'later@example.test', 'role' => 'admin']);
        $this->data($this->send('a-owner', 'PATCH', '/users/' . $new, ['email' => 'later@example.test']), 200);
        self::assertSame(204, $this->send('a-owner', 'DELETE', '/users/' . $new)->getStatusCode());
        self::assertSame(404, $this->accept($token, [], 'new')->getStatusCode());
        self::assertSame('removed', $this->membership('a', 'new')[1] ?? null);
    }

    public function testASuspensionCannotBeAvoided(): void
    {
        $this->setStatus('a', 'a-member', MembershipStatus::SUSPENDED);
        self::assertSame(409, $this->send('a-owner', 'POST', '/invitations', ['email' => 'a-member@example.test'])->getStatusCode());

        $this->setStatus('a', 'a-member', MembershipStatus::REMOVED);
        $token = $this->invite('a-owner', ['email' => 'a-member@example.test']);
        $this->setStatus('a', 'a-member', MembershipStatus::SUSPENDED);
        self::assertSame(403, $this->accept($token, [], 'a-member')->getStatusCode());
        self::assertSame('suspended', $this->membership('a', 'a-member')[1] ?? null);
    }

    public function testTheAnswerDoesNotTellWhetherAnAccountExists(): void
    {
        $answers = [];
        foreach ([self::NEW, 'b-owner@example.test'] as $email) {
            $response = $this->send('a-manager', 'POST', '/invitations', ['email' => $email]);
            $data = $this->data($response, 201);
            $answers[] = array_diff_key($data, array_flip(['id', 'email', 'created_at', 'expires_at']));
        }
        self::assertSame($answers[0], $answers[1]);
        self::assertSame(409, $this->send('a-manager', 'POST', '/invitations', ['email' => self::NEW])->getStatusCode());
        self::assertSame(409, $this->send('a-manager', 'POST', '/invitations', ['email' => 'a-member@example.test'])->getStatusCode());
        // Another organization learns nothing and is not in the way.
        self::assertSame(201, $this->send('b-manager', 'POST', '/invitations', ['email' => self::NEW])->getStatusCode());
    }

    public function testNobodyInvitesAboveWhatTheyCanGive(): void
    {
        foreach ([['a-member', 'member'], ['a-manager', 'manager'], ['a-admin', 'admin'], ['a-owner', 'owner']] as [$actor, $role]) {
            self::assertSame(403, $this->send($actor, 'POST', '/invitations', ['email' => self::NEW, 'role' => $role])->getStatusCode(), $actor);
        }
        self::assertSame(403, $this->send('a-member', 'GET', '/invitations')->getStatusCode());

        $limited = $this->role('a', ['name' => 'Inviter', 'level' => 'admin', 'permissions' => ['users.invite', 'items.read']]);
        $this->assign('a-member', $limited);
        self::assertSame(403, $this->send('a-member', 'POST', '/invitations', ['email' => self::NEW, 'role' => 'manager'])->getStatusCode());
        self::assertSame(403, $this->send('a-member', 'POST', '/invitations', ['email' => self::NEW])->getStatusCode(), 'A member can do more than this inviter.');

        // Nor through an invitation made by someone higher.
        $invitation = $this->data($this->send('a-owner', 'POST', '/invitations', ['email' => self::NEW, 'role' => 'admin']), 201)['id'];
        foreach (['a-manager', 'a-admin'] as $actor) {
            self::assertSame(403, $this->send($actor, 'POST', "/invitations/{$invitation}/resend")->getStatusCode());
            self::assertSame(403, $this->send($actor, 'DELETE', "/invitations/{$invitation}")->getStatusCode());
        }
    }

    /** @param \Closure(self): void $change */
    #[DataProvider('lossesOfRight')]
    public function testAnInvitationStopsWithTheRightOfWhoSentIt(\Closure $change): void
    {
        $token = $this->invite('a-admin', ['email' => self::NEW, 'role' => 'manager']);
        $this->data($this->send(null, 'POST', '/invitations/lookup', ['token' => $token]), 200);
        $change($this);

        self::assertSame(404, $this->send(null, 'POST', '/invitations/lookup', ['token' => $token])->getStatusCode());
        self::assertSame(404, $this->accept($token, ['name' => 'x', 'password' => self::PASSWORD])->getStatusCode());
        self::assertNull($this->entityManager()->getRepository(User::class)->findOneBy(['email' => self::NEW]));

        // Someone else can answer for it.
        $id = $this->data($this->send('a-owner', 'GET', '/invitations'), 200)[0]['id'];
        $resent = $this->data($this->send('a-owner', 'POST', "/invitations/{$id}/resend"), 200);
        self::assertSame($this->ids['a-owner'], $resent['invited_by']);
        $this->work();
        $this->data($this->accept($this->mailer->sent[1]['token'], ['name' => 'x', 'password' => self::PASSWORD]), 200);
    }

    /** @return iterable<string, array{\Closure(self): void}> */
    public static function lossesOfRight(): iterable
    {
        yield 'removed' => [static fn (self $test) => $test->setStatus('a', 'a-admin', MembershipStatus::REMOVED)];
        yield 'suspended' => [static fn (self $test) => $test->setStatus('a', 'a-admin', MembershipStatus::SUSPENDED)];
        yield 'demoted' => [static fn (self $test) => self::assertSame(200, $test->send('a-owner', 'PATCH', '/users/' . $test->ids['a-admin'], ['role' => 'manager'])->getStatusCode())];
        yield 'no longer allowed to invite' => [static fn (self $test) => $test->assign('a-admin', $test->role('a', ['name' => 'R', 'level' => 'admin', 'permissions' => array_values(array_diff($test->permissionsOf('a-owner'), ['users.invite']))]))];
        yield 'account suspended' => [static function (self $test): void {
            $entityManager = $test->entityManager();
            $entityManager->find(User::class, $test->ids['a-admin'])?->setStatus('suspended');
            $entityManager->flush();
        }];
    }

    public function testInvitingAndChoosingARoleAreSeparateRights(): void
    {
        $all = $this->permissionsOf('a-owner');
        $invitesOnly = $this->role('a', ['name' => 'Invites', 'level' => 'admin', 'permissions' => array_values(array_diff($all, ['roles.assign']))]);
        $noInvitations = $this->role('a', ['name' => 'None', 'level' => 'admin', 'permissions' => array_values(array_diff($all, ['users.invite']))]);
        $reader = $this->role('a', ['name' => 'Reader', 'permissions' => ['items.read']]);
        $this->assign('a-admin', $invitesOnly);
        self::assertSame(403, $this->send('a-admin', 'POST', '/invitations', ['email' => self::NEW, 'role_id' => $reader])->getStatusCode());
        $token = $this->invite('a-admin', ['email' => self::NEW]);

        $this->assign('a-admin', $noInvitations);
        self::assertSame(404, $this->accept($token, ['name' => 'x', 'password' => self::PASSWORD])->getStatusCode());
    }

    public function testOnlyTheLastLinkWorks(): void
    {
        $first = $this->invite('a-owner', ['email' => self::NEW]);
        $id = $this->data($this->send('a-owner', 'GET', '/invitations'), 200)[0]['id'];
        $this->data($this->send('a-owner', 'POST', "/invitations/{$id}/resend"), 200);
        self::assertSame(404, $this->send(null, 'POST', '/invitations/lookup', ['token' => $first])->getStatusCode(), 'Cancelled before the new email leaves.');
        $this->data($this->send('a-owner', 'POST', "/invitations/{$id}/resend"), 200);
        $this->work();
        self::assertCount(2, $this->mailer->sent, 'The request in between sends nothing.');

        self::assertSame(204, $this->send('a-owner', 'DELETE', "/invitations/{$id}")->getStatusCode());
        self::assertSame(404, $this->send(null, 'POST', '/invitations/lookup', ['token' => $this->mailer->sent[1]['token']])->getStatusCode());
        self::assertSame(404, $this->send('a-owner', 'DELETE', "/invitations/{$id}")->getStatusCode());
    }

    public function testAnExpiredLinkOrAClosedOrganizationIsRefused(): void
    {
        $token = $this->invite('a-owner', ['email' => self::NEW]);
        $connection = $this->entityManager()->getConnection();
        $expiry = $connection->fetchOne('SELECT expires_at FROM organization_invitations');
        $connection->executeStatement("UPDATE organization_invitations SET expires_at = '2020-01-01 00:00:00+00'");
        self::assertSame(404, $this->accept($token, ['name' => 'x', 'password' => self::PASSWORD])->getStatusCode());
        self::assertTrue($this->data($this->send('a-owner', 'GET', '/invitations'), 200)[0]['expired']);

        $connection->executeStatement('UPDATE organization_invitations SET expires_at = ?', [$expiry]);
        $other = $this->invite('platform', ['email' => 'other@example.test'], 'a');
        $connection->executeStatement('UPDATE organizations SET status = ? WHERE slug = ?', [OrganizationStatus::SUSPENDED->value, 'a']);
        foreach ([$token, $other] as $link) {
            self::assertSame(404, $this->accept($link, ['name' => 'x', 'password' => self::PASSWORD])->getStatusCode());
        }
    }

    public function testAFailedEmailIsSentAgainWithAnotherToken(): void
    {
        $this->mailer->fails = true;
        $this->data($this->send('a-owner', 'POST', '/invitations', ['email' => self::NEW]), 201);
        $this->work();
        self::assertNull($this->data($this->send('a-owner', 'GET', '/invitations'), 200)[0]['sent_at']);
        $this->mailer->fails = false;
        $this->entityManager()->getConnection()->executeStatement("UPDATE outbox_events SET available_at = '2020-01-01 00:00:00+00'");
        $this->work();

        self::assertCount(2, $this->mailer->sent);
        self::assertNotNull($this->data($this->send('a-owner', 'GET', '/invitations'), 200)[0]['sent_at']);
        self::assertSame(404, $this->send(null, 'POST', '/invitations/lookup', ['token' => $this->mailer->sent[0]['token']])->getStatusCode());
        self::assertSame(200, $this->send(null, 'POST', '/invitations/lookup', ['token' => $this->mailer->sent[1]['token']])->getStatusCode());
    }

    public function testTheTokenIsStoredNowhere(): void
    {
        $token = $this->invite('a-owner', ['email' => self::NEW]);
        $this->data($this->send(null, 'POST', '/invitations/lookup', ['token' => $token]), 200);
        $this->data($this->accept($token, ['name' => 'x', 'password' => self::PASSWORD]), 200);
        $connection = $this->entityManager()->getConnection();
        foreach (['organization_invitations', 'outbox_events', 'audit_logs', 'idempotency_keys'] as $table) {
            $rows = (string) json_encode($connection->fetchAllAssociative("SELECT * FROM {$table}"));
            self::assertStringNotContainsString($token, $rows, $table);
            self::assertStringNotContainsString(self::PASSWORD, $rows, $table);
        }

        $newId = $connection->fetchOne('SELECT id FROM users WHERE email = ?', [self::NEW]);
        $log = $connection->fetchAllAssociative("SELECT action, user_id, organization_id FROM audit_logs WHERE action LIKE 'api.invitations.%'");
        self::assertEqualsCanonicalizing([
            ['action' => 'api.invitations.create', 'user_id' => $this->ids['a-owner'], 'organization_id' => $this->organizations['a']],
            ['action' => 'api.invitations.lookup', 'user_id' => null, 'organization_id' => $this->organizations['a']],
            ['action' => 'api.invitations.accept', 'user_id' => $newId, 'organization_id' => $this->organizations['a']],
        ], $log);
    }

    public function testAnotherOrganizationSeesNoInvitation(): void
    {
        $id = $this->data($this->send('a-owner', 'POST', '/invitations', ['email' => self::NEW]), 201)['id'];
        foreach (['b-owner' => '', 'platform' => 'b'] as $actor => $organization) {
            self::assertSame([], $this->data($this->send($actor, 'GET', '/invitations', null, $organization), 200));
            self::assertSame(404, $this->send($actor, 'DELETE', "/invitations/{$id}", null, $organization)->getStatusCode());
            self::assertSame(404, $this->send($actor, 'POST', "/invitations/{$id}/resend", null, $organization)->getStatusCode());
        }
        $foreign = $this->role('b', ['name' => 'R', 'permissions' => []]);
        self::assertSame(400, $this->send('a-owner', 'POST', '/invitations', ['email' => 'x@example.test', 'role_id' => $foreign])->getStatusCode());
        self::assertSame(400, $this->send('platform', 'GET', '/invitations')->getStatusCode(), 'An organization must be named.');
    }

    public function testACustomRoleIsGivenAndCannotBeDeletedMeanwhile(): void
    {
        $role = $this->role('a', ['name' => 'Reader', 'permissions' => ['items.read']]);
        $token = $this->invite('a-owner', ['email' => self::NEW, 'role_id' => $role]);
        self::assertSame(409, $this->send('a-owner', 'DELETE', '/roles/' . $role)->getStatusCode());
        $this->data($this->accept($token, ['name' => 'New', 'password' => self::PASSWORD]), 200);

        $login = $this->cookiesFrom($this->jsonRequest('POST', '/api/v1/auth/login', [], [], ['email' => self::NEW, 'password' => self::PASSWORD]));
        self::assertSame(['items.read'], $this->data($this->jsonRequest('GET', '/api/v1/me/permissions', [], $login), 200)['permissions']);
    }

    public function testAPlatformAdministratorInvitesTheFirstOwner(): void
    {
        $token = $this->invite('platform', ['email' => self::NEW, 'role' => 'owner'], 'a');
        $this->data($this->accept($token, ['name' => 'New', 'password' => self::PASSWORD]), 200);
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => self::NEW]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame([User::ROLE_MEMBER], $user->getRoleNames());
    }

    public function testInvalidInputIsRejected(): void
    {
        foreach ([
            [], ['email' => 'x'], ['email' => ['x@example.test']], ['email' => str_repeat('x', 250) . '@example.test'],
            ['email' => "x@example.test\nBcc: y@example.test"], ['email' => self::NEW, 'role' => 'boss'], ['email' => self::NEW, 'role' => ['member']],
            ['email' => self::NEW, 'role_id' => 'nothing'], ['email' => self::NEW, 'role' => 'member', 'role_id' => 'nothing'],
        ] as $body) {
            self::assertSame(400, $this->send('a-owner', 'POST', '/invitations', $body)->getStatusCode(), (string) json_encode($body));
        }
        foreach ([[], ['token' => ''], ['token' => ['x']], ['token' => str_repeat('x', 43)], ['token' => str_repeat('x', 5000)]] as $body) {
            self::assertSame(404, $this->send(null, 'POST', '/invitations/lookup', $body)->getStatusCode());
        }
    }

    public function testGuessingAndFloodingAreLimited(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(404, $this->send(null, 'POST', '/invitations/accept', ['token' => str_repeat('x', 43)])->getStatusCode());
        }
        self::assertSame(429, $this->send(null, 'POST', '/invitations/accept', ['token' => str_repeat('x', 43)])->getStatusCode());

        $id = $this->data($this->send('a-owner', 'POST', '/invitations', ['email' => self::NEW]), 201)['id'];
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(200, $this->send('a-owner', 'POST', "/invitations/{$id}/resend")->getStatusCode());
        }
        $refused = $this->send('a-owner', 'POST', "/invitations/{$id}/resend");
        self::assertSame(429, $refused->getStatusCode());
        self::assertNotNull($refused->headers->get('Retry-After'));
        // Cancelling and starting again does not help.
        self::assertSame(204, $this->send('a-owner', 'DELETE', "/invitations/{$id}")->getStatusCode());
        self::assertSame(429, $this->send('a-owner', 'POST', '/invitations', ['email' => self::NEW])->getStatusCode());
        self::assertSame([], $this->data($this->send('a-owner', 'GET', '/invitations'), 200));
    }

    /** @param array<string, mixed> $body */
    private function invite(string $actor, array $body, string $organization = ''): string
    {
        $this->data($this->send($actor, 'POST', '/invitations', $body, $organization), 201);
        $this->work();

        return $this->mailer->sent[array_key_last($this->mailer->sent)]['token'];
    }

    private function work(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $container->set(InvitationMailerInterface::class, $this->mailer);
        $publisher = $container->get(OutboxPublisher::class);
        while ($publisher->publishOne()) {
        }
        $container->get(EntityManagerInterface::class)->clear();
    }

    /** @param array<string, mixed> $body */
    private function accept(string $token, array $body, ?string $actor = null): Response
    {
        return $this->send($actor, 'POST', '/invitations/accept', $body + ['token' => $token]);
    }

    /** @param array<string, mixed> $body */
    private function role(string $organization, array $body): string
    {
        return $this->data($this->send($organization . '-owner', 'POST', '/roles', $body), 201)['id'];
    }

    private function assign(string $name, string $role): void
    {
        $this->data($this->send('a-owner', 'PATCH', '/users/' . $this->ids[$name], ['role_id' => $role]), 200);
    }

    /** @return list<string> */
    private function permissionsOf(string $name): array
    {
        return $this->data($this->send($name, 'GET', '/me/permissions'), 200)['permissions'];
    }

    private function setStatus(string $organization, string $user, MembershipStatus $status): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE organization_memberships SET status = ? WHERE organization_id = ? AND user_id = ?',
            [$status->value, $this->organizations[$organization], $this->ids[$user]],
        );
    }

    /** @return array{string, string, bool}|null role, status, default */
    private function membership(string $organization, string $user): ?array
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $membership = $entityManager->getRepository(OrganizationMembership::class)->findOneBy([
            'organization' => $this->organizations[$organization],
            'user' => $this->ids[$user],
        ]);

        return $membership === null ? null : [$membership->getRole()->value, $membership->getStatus()->value, $membership->isDefault()];
    }

    /** @param array<string, mixed>|null $json */
    private function send(?string $actor, string $method, string $path, ?array $json = null, string $organization = ''): Response
    {
        return $this->jsonRequest(
            $method,
            '/api/v1' . $path,
            $organization === '' ? [] : ['X-Organization' => $organization],
            $actor === null ? [] : ['access_token' => (new JwtService())->issueAccessToken($this->ids[$actor], [User::ROLE_MEMBER])],
            $json,
        );
    }

    /** @return array<mixed> */
    private function data(Response $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode((string) $response->getContent())['data'];
    }
}
