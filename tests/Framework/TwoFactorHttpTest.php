<?php

declare(strict_types=1);

namespace Tests\Framework;

use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Application\Contracts\CacheStoreInterface;
use Libok\Application\UseCases\TwoFactor\ReencryptSecretsUseCase;
use Libok\Application\UseCases\TwoFactor\ResetTwoFactorUseCase;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Entities\AuditLog;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Middleware\OperatorMiddleware;
use Libok\Infrastructure\Queue\OutboxPublisher;
use Libok\Infrastructure\Services\JwtService;
use Libok\Infrastructure\Services\PasswordService;
use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\TotpService;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordingAccountMailer;

/**
 * Two-factor sign-in, and organizations and platforms that require it.
 */
final class TwoFactorHttpTest extends KernelTestCase
{
    private const ADA = 'ada@example.test';
    private const PASSWORD = 'password123';

    /** @var array<string, mixed> */
    private array $environment;
    private string $ada;
    private string $secret = '';
    /** @var list<string> */
    private array $recoveryCodes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = $_ENV;
        $this->ensureSchema();
        $this->ada = $this->account(self::ADA);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        parent::tearDown();
    }

    public function testItIsTurnedOnWithThePasswordAndACode(): void
    {
        $other = $this->signedIn();
        $cookies = $this->signedIn();
        self::assertSame(['enabled' => false, 'enabled_at' => null, 'recovery_codes_left' => 0], $this->state($cookies));
        self::assertSame([403, 'account.wrong_password'], $this->outcome($this->post('/me/two-factor/start', $cookies, ['current_password' => 'wrong'])));
        self::assertSame([409, 'conflict'], $this->outcome($this->post('/me/two-factor/confirm', $cookies, ['two_factor_code' => '123456'])));

        $first = $this->data($this->post('/me/two-factor/start', $cookies, ['current_password' => self::PASSWORD]))['secret'];
        $started = $this->data($this->post('/me/two-factor/start', $cookies, ['current_password' => self::PASSWORD]));
        self::assertNotSame($first, $started['secret']);
        self::assertStringContainsString('secret=' . $started['secret'], $started['otpauth_uri']);
        self::assertStringNotContainsString($started['secret'], $this->stored('secret'));
        self::assertSame($started['secret'], SecretCipher::fromEnvironment()->decrypt($this->stored('secret'), 'two-factor:' . $this->ada), 'Tied to the account.');
        self::assertSame(200, $this->login()->getStatusCode(), 'Nothing is asked before the first code.');
        self::assertFalse($this->state($cookies)['enabled']);

        self::assertSame([403, 'account.wrong_two_factor_code'], $this->outcome($this->post('/me/two-factor/confirm', $cookies, ['two_factor_code' => $this->code($first)])));
        $confirmed = $this->post('/me/two-factor/confirm', $cookies, ['two_factor_code' => $this->code($started['secret'])]);
        $codes = $this->data($confirmed)['recovery_codes'];
        self::assertCount(8, array_unique($codes));
        self::assertMatchesRegularExpression('/^([A-Z2-9]{4}-){3}[A-Z2-9]{4}$/', $codes[0]);
        foreach ($codes as $code) {
            self::assertStringNotContainsString($code, $this->stored('recovery_codes'));
        }

        self::assertSame(['enabled' => true, 'recovery_codes_left' => 8], array_diff_key($this->state($cookies), ['enabled_at' => 0]));
        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/me', [], $other)->getStatusCode(), 'It began without a code.');
        self::assertSame([409, 'conflict'], $this->outcome($this->post('/me/two-factor/start', $cookies, ['current_password' => self::PASSWORD])));
        self::assertSame([self::ADA . ' on'], $this->notices());
    }

    public function testASecretShownLongAgoCannotBeConfirmed(): void
    {
        $cookies = $this->signedIn();
        $secret = $this->data($this->post('/me/two-factor/start', $cookies, ['current_password' => self::PASSWORD]))['secret'];
        $this->entityManager()->getConnection()->executeStatement("UPDATE user_two_factor SET created_at = '2026-01-01 00:00:00'");
        self::assertSame([409, 'conflict'], $this->outcome($this->post('/me/two-factor/confirm', $cookies, ['two_factor_code' => $this->code($secret)])));
    }

    public function testWhoeverChoseThePasswordCannotPutTheirPhoneOnTheAccount(): void
    {
        $id = $this->account('new@example.test', byOwner: false);
        self::assertSame([403, 'account.own_password_required'], $this->outcome($this->post('/me/two-factor/start', $this->sessionOf($id), ['current_password' => self::PASSWORD])));
    }

    public function testASignInNeedsThePasswordThenACodeThatWorksOnce(): void
    {
        $this->turnOn();
        $sessions = $this->sessions();
        $first = $this->login();
        self::assertSame([401, 'auth.two_factor_required'], $this->outcome($first));
        self::assertSame(['two_factor'], array_keys($this->cookiesFrom($first)));
        self::assertStringContainsStringIgnoringCase('httponly', (string) $first->headers->get('Set-Cookie'));
        self::assertStringContainsString('Max-Age=300', (string) $first->headers->get('Set-Cookie'));
        $claims = (new JwtService())->decode($this->cookiesFrom($first)['two_factor']);
        self::assertSame(300, $claims['exp'] - $claims['iat']);
        self::assertSame($sessions, $this->sessions());
        $challenge = $this->cookiesFrom($first);
        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/me', [], ['access_token' => $challenge['two_factor']])->getStatusCode());
        self::assertSame(401, $this->jsonRequest('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $challenge['two_factor']])->getStatusCode());
        self::assertSame([403, 'http.origin_refused'], $this->outcome($this->jsonRequest('POST', '/api/v1/auth/two-factor', ['Origin' => ''], $challenge, ['two_factor_code' => '1'])));

        self::assertSame([401, 'auth.wrong_two_factor_code'], $this->outcome($this->second($challenge, 'not-a-code')));
        self::assertSame(400, $this->second($challenge, ['123456'])->getStatusCode());
        self::assertSame(401, $this->bootApplication()->handle(Request::create('/api/v1/auth/two-factor', 'POST', ['two_factor_code' => '1'], ['two_factor' => ['x' => 'y']], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode());
        $code = $this->freshCode();
        $done = $this->second($challenge, substr($code, 0, 3) . ' ' . substr($code, 3));
        self::assertSame(200, $done->getStatusCode());
        $cookies = $this->cookiesFrom($done);
        self::assertEqualsCanonicalizing(['access_token', 'refresh_token', 'two_factor'], array_keys($cookies));
        self::assertSame('deleted', $cookies['two_factor']);
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/me', [], $cookies)->getStatusCode());
        self::assertSame([401, 'auth.wrong_two_factor_code'], $this->outcome($this->second($challenge, $code)), 'Used.');
        $log = $this->entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'api.auth.two_factor']);
        self::assertInstanceOf(AuditLog::class, $log);
        self::assertSame([$this->ada, '[REDACTED]'], [$log->getUserId(), $log->getPayload()['two_factor_code']]);
    }

    public function testAChallengeEndsWithTimeOrWhenTheAccountChanges(): void
    {
        $this->turnOn();
        $expired = [401, 'auth.two_factor_expired'];
        self::assertSame($expired, $this->outcome($this->second([], $this->freshCode())));
        self::assertSame($expired, $this->outcome($this->second(['two_factor' => 'x'], $this->freshCode())));
        $jwt = new JwtService();
        $fingerprint = $this->fingerprint();
        self::assertSame(200, $this->second(['two_factor' => $jwt->issueChallenge($this->ada, $fingerprint, 60)], $this->freshCode())->getStatusCode(), 'Nothing changed.');
        self::assertSame($expired, $this->outcome($this->second(['two_factor' => $jwt->issueChallenge($this->ada, $fingerprint, -1)], $this->freshCode())));
        self::assertSame($expired, $this->outcome($this->second(['two_factor' => $jwt->issueAccessToken($this->ada, [], ['fpr' => $fingerprint])], $this->freshCode())));

        foreach (["UPDATE users SET status = 'suspended'", "UPDATE users SET status = 'active', password = 'x'", "UPDATE user_two_factor SET secret = 'another'", 'UPDATE user_two_factor SET confirmed_at = NULL'] as $change) {
            $this->entityManager()->getConnection()->executeStatement("UPDATE users SET status = 'active'");
            $challenge = ['two_factor' => $jwt->issueChallenge($this->ada, $this->fingerprint(), 60)];
            $this->entityManager()->getConnection()->executeStatement($change);
            self::assertSame($expired, $this->outcome($this->second($challenge, $this->freshCode())), $change);
        }
    }

    public function testWrongCodesPauseTheSecondStepAndThePasswordDoesNotResetThem(): void
    {
        $this->turnOn();
        for ($i = 1; $i <= 5; ++$i) {
            // A right password in between, as someone who has it would do.
            $outcomes[] = $this->outcome($last = $this->second($this->cookiesFrom($this->login()), '00000' . $i))[1];
        }
        self::assertSame([...array_fill(0, 4, 'auth.wrong_two_factor_code'), 'auth.two_factor_paused'], $outcomes);
        self::assertSame('900', $last->headers->get('Retry-After'));
        $challenge = $this->cookiesFrom($this->login());
        self::assertSame([429, 'auth.two_factor_paused'], $this->outcome($this->second($challenge, $this->freshCode())));
        self::assertSame([429, 'auth.two_factor_paused'], $this->outcome($this->second($challenge, $this->recoveryCodes[0])));
        self::assertSame(1, $this->audited('security.two_factor_paused'));
        // The count began with the first wrong code, so it ends before the pause.
        $this->cache()->delete('two-factor-failures:' . $this->ada);
        self::assertSame([429, 'auth.two_factor_paused'], $this->outcome($this->second($challenge, $this->freshCode())));
        self::assertSame(8, $this->state($this->sessionOf($this->ada, true))['recovery_codes_left']);
    }

    public function testARightCodeForgetsTheWrongOnes(): void
    {
        $this->turnOn();
        for ($round = 0; $round < 2; ++$round) {
            $challenge = $this->cookiesFrom($this->login());
            for ($i = 0; $i < 4; ++$i) {
                self::assertSame(401, $this->second($challenge, 'wrong')->getStatusCode());
            }
            self::assertSame(200, $this->second($challenge, $this->freshCode())->getStatusCode());
        }
    }

    public function testARecoveryCodeWorksOnceAndCanBeReplaced(): void
    {
        $cookies = $this->turnOn();
        $code = $this->recoveryCodes[3];
        self::assertSame(200, $this->second($this->cookiesFrom($this->login()), strtolower(str_replace('-', ' ', $code)))->getStatusCode());
        self::assertSame(401, $this->second($this->cookiesFrom($this->login()), $code)->getStatusCode());
        self::assertSame(7, $this->state($cookies)['recovery_codes_left']);
        self::assertSame(1, $this->audited('security.recovery_code_used'));

        $body = ['current_password' => self::PASSWORD, 'two_factor_code' => $this->freshCode()];
        self::assertSame([403, 'account.wrong_password'], $this->outcome($this->post('/me/two-factor/recovery-codes', $cookies, ['current_password' => 'wrong'] + $body)));
        $renewed = $this->data($this->post('/me/two-factor/recovery-codes', $cookies, $body))['recovery_codes'];
        self::assertSame(401, $this->second($this->cookiesFrom($this->login()), $this->recoveryCodes[0])->getStatusCode());
        self::assertSame(200, $this->second($this->cookiesFrom($this->login()), $renewed[0])->getStatusCode());
    }

    public function testItIsTurnedOffWithThePasswordAndACode(): void
    {
        $cookies = $this->turnOn();
        $other = $this->cookiesFrom($this->second($this->cookiesFrom($this->login()), $this->freshCode()));
        $off = fn (string $password, string $code): array => $this->outcome($this->post('/me/two-factor/off', $cookies, ['current_password' => $password, 'two_factor_code' => $code]));
        self::assertSame([403, 'account.wrong_password'], $off('wrong', $this->freshCode()));
        self::assertSame([403, 'account.wrong_two_factor_code'], $off(self::PASSWORD, 'wrong'));
        self::assertSame(200, $off(self::PASSWORD, $this->freshCode())[0]);

        self::assertFalse($this->state($cookies)['enabled']);
        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/me', [], $other)->getStatusCode());
        self::assertSame([null], $this->entityManager()->getConnection()->fetchFirstColumn('SELECT two_factor_at FROM user_sessions'));
        self::assertSame(200, $this->login()->getStatusCode());
        self::assertSame([self::ADA . ' on', self::ADA . ' off'], $this->notices());
        self::assertSame([409, 'conflict'], $off(self::PASSWORD, '123456'));
    }

    public function testAPasswordResetDoesNotTurnItOff(): void
    {
        $this->turnOn();
        $entityManager = $this->entityManager();
        $token = new AccountToken($entityManager->find(User::class, $this->ada) ?? throw new \LogicException(), AccountTokenPurpose::PASSWORD_RESET, self::ADA);
        $link = $token->issue();
        $entityManager->persist($token);
        $entityManager->flush();
        $entityManager->clear();
        self::assertSame(200, $this->post('/auth/password/reset', [], ['token' => $link, 'password' => 'another-password'])->getStatusCode());
        self::assertSame([401, 'auth.two_factor_required'], $this->outcome($this->login('another-password')));
    }

    public function testWithoutTheKeyNobodyGetsInWithThePasswordAlone(): void
    {
        $cookies = $this->turnOn();
        foreach (['', 'malformed', 'ff' . substr((string) $_ENV['APP_ENCRYPTION_KEY'], 2)] as $key) {
            $_ENV['APP_ENCRYPTION_KEY'] = $key;
            $challenge = $this->login();
            self::assertSame([401, 'auth.two_factor_required'], $this->outcome($challenge));
            // Not wrong, so it may not use up the tries that a recovery code needs.
            for ($i = 0; $i < 6; ++$i) {
                self::assertSame([503, 'auth.two_factor_unavailable'], $this->outcome($this->second($this->cookiesFrom($challenge), $this->freshCode())));
            }
            self::assertSame([401, 'auth.wrong_two_factor_code'], $this->outcome($this->second($this->cookiesFrom($challenge), 'wrong')));
            self::assertSame(200, $this->second($this->cookiesFrom($challenge), (string) array_pop($this->recoveryCodes))->getStatusCode());
        }
        $_ENV['APP_ENCRYPTION_KEY'] = '';
        $bob = $this->sessionOf($this->account('bob@example.test'));
        self::assertSame([503, 'auth.two_factor_unavailable'], $this->outcome($this->post('/me/two-factor/start', $bob, ['current_password' => self::PASSWORD])));
        self::assertTrue($this->state($cookies)['enabled']);
        $this->expectException(\RuntimeException::class);
        $this->command(ReencryptSecretsUseCase::class);
    }

    public function testTheKeyCanBeReplacedWithoutSettingUpAgain(): void
    {
        $this->turnOn();
        $old = (string) $_ENV['APP_ENCRYPTION_KEY'];
        $_ENV['APP_ENCRYPTION_KEY'] = 'ff' . substr($old, 2);
        self::assertSame(['changed' => 0, 'unreadable' => 1], $this->command(ReencryptSecretsUseCase::class));
        $_ENV['APP_ENCRYPTION_KEY_PREVIOUS'] = 'malformed';
        try {
            $this->command(ReencryptSecretsUseCase::class);
            self::fail('A malformed key must not go unnoticed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('APP_ENCRYPTION_KEY_PREVIOUS', $error->getMessage());
        }
        $_ENV['APP_ENCRYPTION_KEY_PREVIOUS'] = $old;
        self::assertSame(['changed' => 1, 'unreadable' => 0], $this->command(ReencryptSecretsUseCase::class));
        self::assertSame(['changed' => 0, 'unreadable' => 0], $this->command(ReencryptSecretsUseCase::class));
        unset($_ENV['APP_ENCRYPTION_KEY_PREVIOUS']);
        self::assertSame(200, $this->second($this->cookiesFrom($this->login()), $this->freshCode())->getStatusCode());
    }

    public function testTheCommandLineResetsItForSomeoneWhoLostEverything(): void
    {
        $cookies = $this->turnOn();
        $this->cache()->set('two-factor-pause:' . $this->ada, time() + 900, 900);
        self::assertFalse($this->command(ResetTwoFactorUseCase::class, 'nobody@example.test'));
        self::assertTrue($this->command(ResetTwoFactorUseCase::class, ' ADA@example.test '));
        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/me', [], $cookies)->getStatusCode());
        self::assertSame(200, $this->login()->getStatusCode());
        self::assertSame(1, $this->audited('security.two_factor_reset'));
        self::assertSame([self::ADA . ' on', self::ADA . ' off'], $this->notices());
        self::assertFalse($this->command(ResetTwoFactorUseCase::class, self::ADA));
        self::assertNull($this->cache()->get('two-factor-pause:' . $this->ada));
    }

    public function testAnOrganizationCanRequireIt(): void
    {
        $one = $this->organization('one');
        $two = $this->organization('two');
        $this->addMembership($one, self::ADA, MembershipRole::OWNER);
        $bob = $this->sessionOf($this->account('bob@example.test'));
        $this->addMembership($one, 'bob@example.test', MembershipRole::ADMIN);
        $this->addMembership($two, 'bob@example.test', MembershipRole::MEMBER, false);
        $set = fn (array $cookies, mixed $value): array => $this->outcome($this->jsonRequest('PATCH', '/api/v1/organization/security', ['X-Organization' => 'one'], $cookies, ['two_factor_required' => $value]));
        $items = fn (array $cookies, string $slug): array => $this->outcome($this->jsonRequest('GET', '/api/v1/items', ['X-Organization' => $slug], $cookies));

        self::assertSame(403, $set($bob, true)[0], 'Only an owner decides.');
        self::assertSame([409, 'organization.own_two_factor_required'], $set($this->sessionOf($this->ada), true));
        $ada = $this->turnOn();
        self::assertSame(400, $set($ada, 'yes')[0]);
        self::assertSame(200, $set($ada, true)[0]);

        $refused = [403, 'organization.two_factor_required'];
        self::assertSame($refused, $items($bob, 'one'));
        self::assertSame($refused, $this->outcome($this->jsonRequest('GET', '/api/v1/users', ['X-Organization' => 'one'], $bob)));
        self::assertSame($refused, $this->outcome($this->jsonRequest('GET', '/api/v1/users', ['X-Organization' => 'one'], $this->sessionOf($this->account('root@example.test', [User::ROLE_SUPER_ADMIN])))));
        self::assertSame($refused, $items($this->sessionOf($this->ada), 'one'), 'The session counts, not the account.');
        self::assertSame(200, $items($bob, 'two')[0]);
        self::assertSame(200, $items($ada, 'one')[0]);
        self::assertSame(['one' => true, 'two' => false], array_column($this->data($this->jsonRequest('GET', '/api/v1/me/organizations', [], $bob)), 'two_factor_required', 'slug'));

        // Renewing the session keeps it.
        $renewed = $this->cookiesFrom($this->jsonRequest('POST', '/api/v1/auth/refresh', [], $this->cookiesFrom($this->second($this->cookiesFrom($this->login()), $this->freshCode()))));
        self::assertSame(200, $items($renewed, 'one')[0]);
        self::assertSame(200, $set($ada, false)[0]);
        self::assertSame(200, $items($bob, 'one')[0]);
        self::assertSame(2, $this->audited('api.organization.security_changed'));
    }

    public function testThePlatformCanRequireItFromItsAdministrators(): void
    {
        $root = $this->account('root@example.test', [User::ROLE_SUPER_ADMIN]);
        $users = fn (bool $twoFactor): array => $this->outcome($this->jsonRequest('GET', '/api/v1/users', [], $this->sessionOf($root, $twoFactor)));
        self::assertSame(200, $users(false)[0]);
        $_ENV['PLATFORM_TWO_FACTOR_REQUIRED'] = 'true';
        self::assertSame([403, 'platform.two_factor_required'], $users(false));
        self::assertSame(200, $users(true)[0]);
        foreach (['required' => 403, 'false' => 200, '' => 200] as $value => $expected) {
            $_ENV['PLATFORM_TWO_FACTOR_REQUIRED'] = (string) $value;
            self::assertSame($expected, $users(false)[0], 'Value: ' . $value);
        }
        $_ENV['PLATFORM_TWO_FACTOR_REQUIRED'] = '1';
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/me/two-factor', [], $this->sessionOf($root))->getStatusCode(), 'They can still set it up.');

        // A product may use this one on its own routes.
        $operator = static function (string $role): int {
            $request = new Request();
            $request->attributes->set('auth_roles', [$role]);

            return (new OperatorMiddleware())->process($request, static fn (): Response => new Response())->getStatusCode();
        };
        self::assertSame([403, 200], [$operator(User::ROLE_SUPER_ADMIN), $operator(User::ROLE_ADMIN)]);

        session_start();
        try {
            self::assertSame(302, $this->kernelRequest('POST', '/login', [], [], ['email' => 'root@example.test', 'password' => self::PASSWORD])->getStatusCode());
            self::assertSame(403, $this->kernelRequest('GET', '/users')->getStatusCode());
            $this->entityManager()->getConnection()->executeStatement('UPDATE user_sessions SET two_factor_at = created_at');
            self::assertSame(200, $this->kernelRequest('GET', '/users')->getStatusCode());
        } finally {
            session_destroy();
            $_SESSION = [];
        }
    }

    public function testTheHtmlSignInAsksForTheCode(): void
    {
        $this->turnOn();
        $login = fn (): Response => $this->kernelRequest('POST', '/login', [], [], ['email' => self::ADA, 'password' => self::PASSWORD]);
        $second = fn (string $code): Response => $this->kernelRequest('POST', '/login/two-factor', [], [], ['two_factor_code' => $code]);
        session_start();
        try {
            self::assertStringContainsString('Sign in again', (string) $second($this->freshCode())->getContent());
            $asked = $login();
            self::assertStringContainsString('action="/login/two-factor"', (string) $asked->getContent());
            self::assertArrayNotHasKey('user_id', $_SESSION);
            self::assertSame(200, $second('wrong')->getStatusCode());
            self::assertArrayNotHasKey('user_id', $_SESSION);
            $before = session_id();
            self::assertSame(302, $second($this->freshCode())->getStatusCode());
            self::assertSame($this->ada, $_SESSION['user_id']);
            self::assertArrayNotHasKey('two_factor', $_SESSION);
            self::assertNotSame($before, session_id());

            $login();
            for ($i = 0; $i < 5; ++$i) {
                $last = $second('wrong');
            }
            self::assertSame(429, $last->getStatusCode());
            self::assertSame(1, $this->audited('security.two_factor_paused'));
        } finally {
            session_destroy();
            $_SESSION = [];
        }
    }

    /** @param list<string> $roles */
    private function account(string $email, array $roles = [User::ROLE_MEMBER], bool $byOwner = true): string
    {
        $user = new User('Ada', $email, (new PasswordService())->hash(self::PASSWORD), $roles);
        if ($byOwner) {
            $user->markPasswordSetByOwner();
        }
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        return $user->getId();
    }

    private function organization(string $slug): string
    {
        $organization = new Organization($slug, $slug);
        $entityManager = $this->entityManager();
        $entityManager->persist($organization);
        $entityManager->flush();
        $entityManager->clear();

        return $organization->getId();
    }

    /** @return array<string, string> the cookies of the session it was turned on from */
    private function turnOn(): array
    {
        $cookies = $this->signedIn();
        $this->secret = $this->data($this->post('/me/two-factor/start', $cookies, ['current_password' => self::PASSWORD]))['secret'];
        $this->recoveryCodes = $this->data($this->post('/me/two-factor/confirm', $cookies, ['two_factor_code' => $this->code($this->secret)]))['recovery_codes'];

        return $cookies;
    }

    private function code(string $secret): string
    {
        return (new TotpService())->codeAt($secret, time());
    }

    /** As if the last one was used long ago, so that tests need not wait. */
    private function freshCode(): string
    {
        $this->entityManager()->getConnection()->executeStatement('UPDATE user_two_factor SET last_counter = NULL');

        return $this->code($this->secret);
    }

    private function login(string $password = self::PASSWORD): Response
    {
        // Each test signs in more often than one address may.
        $this->forgetAddress();

        return $this->post('/auth/login', [], ['email' => self::ADA, 'password' => $password]);
    }

    /** @param array<string, string> $cookies */
    private function second(array $cookies, mixed $code): Response
    {
        $this->forgetAddress();

        return $this->post('/auth/two-factor', $cookies, ['two_factor_code' => $code]);
    }

    private function forgetAddress(): void
    {
        foreach (['login', 'two-factor'] as $route) {
            @unlink(dirname(__DIR__, 2) . '/storage/cache/app/' . hash('sha256', 'rate-limit:' . hash('sha256', "127.0.0.1:/api/auth/{$route}")) . '.cache');
        }
    }

    /** @return array<string, string> */
    private function signedIn(): array
    {
        $response = $this->login();
        self::assertSame(200, $response->getStatusCode());

        return $this->cookiesFrom($response);
    }

    /** @return array<string, string> */
    private function sessionOf(string $userId, bool $twoFactor = false): array
    {
        $cookies = ['access_token' => $this->accessToken($userId)];
        if ($twoFactor) {
            $this->entityManager()->getConnection()->executeStatement('UPDATE user_sessions SET two_factor_at = created_at WHERE user_id = ?', [$userId]);
        }

        return $cookies;
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $cookies, array $body): Response
    {
        return $this->jsonRequest('POST', '/api/v1' . $path, [], $cookies, $body);
    }

    /** @return array{int, string|null} */
    private function outcome(Response $response): array
    {
        return [$response->getStatusCode(), $this->decode((string) $response->getContent())['code'] ?? null];
    }

    /** @return array<mixed> */
    private function data(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode((string) $response->getContent())['data'];
    }

    /**
     * @param array<string, string> $cookies
     * @return array<mixed>
     */
    private function state(array $cookies): array
    {
        return $this->data($this->jsonRequest('GET', '/api/v1/me/two-factor', [], $cookies));
    }

    private function fingerprint(): string
    {
        return hash('sha256', $this->entityManager()->getConnection()->fetchOne('SELECT password FROM users') . '|' . $this->stored('secret'));
    }

    private function cache(): CacheStoreInterface
    {
        return (require dirname(__DIR__, 2) . '/config/services.php')->get(CacheStoreInterface::class);
    }

    private function stored(string $column): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne("SELECT {$column} FROM user_two_factor");
    }

    private function sessions(): int
    {
        return $this->entityManager()->getRepository(UserSession::class)->count([]);
    }

    private function audited(string $action): int
    {
        return $this->entityManager()->getRepository(AuditLog::class)->count(['action' => $action]);
    }

    /** @return list<string> */
    private function notices(): array
    {
        $mailer = new RecordingAccountMailer();
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $container->set(AccountMailerInterface::class, $mailer);
        $publisher = $container->get(OutboxPublisher::class);
        while ($publisher->publishOne()) {
            continue;
        }

        return $mailer->notices;
    }

    /** As bin/libok does. */
    private function command(string $useCase, mixed ...$arguments): mixed
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';

        return $container->get(OrganizationScope::class)->run(null, static fn (): mixed => $container->get($useCase)->execute(...$arguments));
    }
}
