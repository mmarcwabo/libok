<?php

declare(strict_types=1);

namespace Tests\Framework;

use Libok\Application\Contracts\CacheStoreInterface;
use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Entities\AuditLog;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Framework\Middleware\UploadRateLimitMiddleware;
use Libok\Infrastructure\Services\PasswordService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests from other sites, guessed passwords, and limits.
 */
final class SignInProtectionHttpTest extends KernelTestCase
{
    private const ADA = 'ada@example.test';
    private const PASSWORD = 'password123';

    private string $ada;

    /** @var array<string, mixed> */
    private array $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = $_ENV;
        $entityManager = $this->ensureSchema();
        $user = new User('Ada', self::ADA, (new PasswordService())->hash(self::PASSWORD), [User::ROLE_SUPER_ADMIN]);
        $user->markPasswordSetByOwner();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();
        $this->ada = $user->getId();
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** @return iterable<string, array{array<string, string>, bool}> headers, allowed with cookies */
    public static function origins(): iterable
    {
        yield 'this site' => [['Origin' => 'http://localhost'], true];
        yield 'this site, behind a proxy with TLS' => [['Origin' => 'https://LOCALHOST:443'], true];
        yield 'the front end' => [['Origin' => 'http://localhost:3000'], true];
        yield 'only a referer' => [['Origin' => '', 'Referer' => 'http://localhost:3000/page?x=1'], true];
        yield 'hidden, with a referer' => [['Origin' => 'null', 'Referer' => 'http://localhost/page'], true];
        yield 'nothing' => [['Origin' => ''], false];
        yield 'hidden' => [['Origin' => 'null'], false];
        yield 'another site' => [['Origin' => 'https://evil.test'], false];
        yield 'another site, with a good referer' => [['Origin' => 'https://evil.test', 'Referer' => 'http://localhost/'], false];
        yield 'another port' => [['Origin' => 'http://localhost:8080'], false];
        yield 'a name that starts the same' => [['Origin' => 'http://localhost.evil.test'], false];
        yield 'this name as a user' => [['Origin' => 'http://localhost@evil.test'], false];
        yield 'not a web address' => [['Origin' => 'localhost'], false];
        yield 'another referer' => [['Origin' => '', 'Referer' => 'https://evil.test/http://localhost'], false];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('origins')]
    public function testAChangeWithCookiesMustComeFromAnAllowedSite(array $headers, bool $allowed): void
    {
        $cookies = ['access_token' => $this->accessToken($this->ada)];
        $this->accessToken($this->ada);
        $response = $this->jsonRequest('DELETE', '/api/v1/me/sessions', $headers, $cookies);

        self::assertSame($allowed ? 204 : 403, $response->getStatusCode());
        self::assertSame($allowed ? 1 : 2, $this->entityManager()->getRepository(UserSession::class)->count([]));
        if (!$allowed) {
            self::assertSame('http.origin_refused', $this->decode((string) $response->getContent())['code']);
        }
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/me', $headers, $cookies)->getStatusCode(), 'Reading changes nothing.');
    }

    public function testTheConfiguredSitesAreAllowedAndAnImpossibleHostIsNot(): void
    {
        $_ENV['CORS_ORIGIN'] = 'https://one.test, https://two.test';
        $_ENV['APP_URL'] = 'https://erp.test/start';
        $_ENV['FRONTEND_URL'] = 'https://front.test';
        $status = fn (string $origin, string $host = 'localhost'): int => $this->signIn(self::ADA, self::PASSWORD, '10.0.0.1', ['HTTP_ORIGIN' => $origin, 'HTTP_HOST' => $host])->getStatusCode();

        foreach (['https://one.test', 'https://two.test', 'https://erp.test', 'https://front.test'] as $origin) {
            self::assertSame(200, $status($origin), $origin);
        }
        self::assertSame(403, $status('http://localhost:3000'));
        self::assertSame(403, $status('http://localhost', 'local host'));
    }

    public function testWithoutCookiesOnlyAnotherSiteIsRefused(): void
    {
        $body = ['email' => self::ADA, 'password' => self::PASSWORD];
        self::assertSame(200, $this->jsonRequest('POST', '/api/v1/auth/login', ['Origin' => ''], [], $body)->getStatusCode());
        // It would sign the visitor in to an account of the attacker.
        foreach (['https://evil.test', 'null'] as $origin) {
            self::assertSame(403, $this->jsonRequest('POST', '/api/v1/auth/login', ['Origin' => $origin], [], $body)->getStatusCode());
            self::assertSame(403, $this->kernelRequest('POST', '/login', ['Origin' => $origin], [], $body)->getStatusCode());
        }
        $sessionCookie = [(string) session_name() => 'x'];
        self::assertSame(403, $this->kernelRequest('POST', '/users/delete', ['Origin' => ''], $sessionCookie)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/v1/auth/refresh', ['Origin' => ''], ['refresh_token' => 'x'])->getStatusCode());
    }

    public function testEveryRouteThatChangesSomethingChecksTheOrigin(): void
    {
        $this->bootApplication();
        require dirname(__DIR__, 2) . '/config/app.php';
        /** @var \Libok\Framework\Core\Router $router */
        $checked = 0;
        foreach ($router->routes() as $route) {
            if ($route['method'] !== 'GET') {
                ++$checked;
                self::assertContains('origin', $route['middleware'], $route['method'] . ' ' . $route['pattern']);
            }
        }
        self::assertGreaterThan(40, $checked);
    }

    public function testSignInPausesForAnAccountGuessedFromManyAddresses(): void
    {
        $open = ['access_token' => $this->accessToken($this->ada)];
        $answers = [];
        foreach ([self::ADA, 'nobody@example.test'] as $email) {
            for ($i = 1; $i <= 11; ++$i) {
                $response = $this->signIn($email, $i === 11 ? self::PASSWORD : 'wrong-' . $i, '10.0.0.' . $i);
                $answers[$email][] = [$response->getStatusCode(), $response->getContent()];
            }
            self::assertEqualsWithDelta(900, (int) $response->headers->get('Retry-After'), 5);
        }

        self::assertSame([...array_fill(0, 9, 401), 429, 429], array_column($answers[self::ADA], 0), 'The right password does not help.');
        self::assertSame($answers[self::ADA], $answers['nobody@example.test'], 'Nobody learns which account exists.');
        // The count starts with the first failure, so it ends before the pause.
        (require dirname(__DIR__, 2) . '/config/services.php')->get(CacheStoreInterface::class)->delete('sign-in-failures:' . self::ADA);
        self::assertSame(429, $this->signIn(' ADA@example.test ', self::PASSWORD, '10.0.1.1')->getStatusCode());
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/me', [], $open)->getStatusCode(), 'An open session goes on.');
        $recorded = array_map(
            static fn (AuditLog $log): array => [$log->getUserId(), $log->getPayload()['email'], $log->getIpAddress()],
            $this->entityManager()->getRepository(AuditLog::class)->findBy(['action' => 'security.sign_in_paused']),
        );
        self::assertEqualsCanonicalizing([[$this->ada, self::ADA, '10.0.0.10'], [null, 'nobody@example.test', '10.0.0.10']], $recorded);
    }

    public function testFailuresAreCountedForFifteenMinutes(): void
    {
        $this->signIn(self::ADA, 'wrong', '10.0.0.1');
        $file = dirname(__DIR__, 2) . '/storage/cache/app/' . hash('sha256', 'sign-in-failures:' . self::ADA) . '.cache';
        self::assertEqualsWithDelta(time() + 900, $this->decode((string) file_get_contents($file))['expires_at'], 5);
    }

    public function testAnotherSpellingOfThePathHasNoLimitOfItsOwn(): void
    {
        $body = ['email' => self::ADA, 'password' => self::PASSWORD];
        foreach (['//a/api/v1/auth/login', '//api/v1/auth/login', '/a//api/v1/auth/login'] as $path) {
            self::assertSame(404, $this->jsonRequest('POST', 'http://localhost' . $path, [], [], $body)->getStatusCode(), $path);
        }
    }

    public function testAskingForTheOptionsOfARouteDoesNotRunIt(): void
    {
        session_start();
        try {
            $request = Request::create('/login', 'POST', ['email' => self::ADA, 'password' => self::PASSWORD], server: [
                'HTTP_ORIGIN' => 'https://evil.test', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'OPTIONS',
            ]);
            $response = $this->bootApplication()->handle($request);
            self::assertSame([204, ''], [$response->getStatusCode(), $response->getContent()]);
            self::assertSame(0, $this->entityManager()->getRepository(UserSession::class)->count([]));
        } finally {
            session_destroy();
            $_SESSION = [];
        }
    }

    public function testSimultaneousTriesDoNotExceedTheLimit(): void
    {
        $guard = (require dirname(__DIR__, 2) . '/config/services.php')->get(SignInGuard::class);
        for ($i = 0; $i < 10; ++$i) {
            $guard->attempt(self::ADA);
        }
        self::assertSame(429, $this->signIn(self::ADA, self::PASSWORD, '10.0.0.1')->getStatusCode(), 'Ten are still being checked.');
    }

    public function testWhatIsNoEmailIsRefusedWithoutACount(): void
    {
        foreach ([self::ADA . "\0x", 'nobody', str_repeat('a', 64) . '@' . str_repeat(str_repeat('b', 60) . '.', 4) . 'test'] as $email) {
            for ($i = 0; $i < 11; ++$i) {
                self::assertSame(401, $this->signIn($email, self::PASSWORD, '10.0.0.' . $i)->getStatusCode());
            }
        }
    }

    public function testASuccessfulSignInForgetsEarlierFailures(): void
    {
        for ($round = 0; $round < 2; ++$round) {
            for ($i = 0; $i < 9; ++$i) {
                self::assertSame(401, $this->signIn(self::ADA, 'wrong', "10.{$round}.0.{$i}")->getStatusCode());
            }
            self::assertSame(200, $this->signIn(self::ADA, self::PASSWORD, "10.{$round}.1.1")->getStatusCode());
        }
    }

    public function testAPasswordResetEndsThePause(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->signIn(self::ADA, 'wrong', '10.0.0.' . $i);
        }
        $entityManager = $this->entityManager();
        $user = $entityManager->find(User::class, $this->ada);
        self::assertInstanceOf(User::class, $user);
        $token = new AccountToken($user, AccountTokenPurpose::PASSWORD_RESET, self::ADA);
        $secret = $token->issue();
        $entityManager->persist($token);
        $entityManager->flush();
        $entityManager->clear();

        self::assertSame(200, $this->jsonRequest('POST', '/api/v1/auth/password/reset', [], [], ['token' => $secret, 'password' => 'another-password'])->getStatusCode());
        self::assertSame(200, $this->signIn(self::ADA, 'another-password', '10.0.1.1')->getStatusCode());
    }

    public function testTheHtmlSignInSharesThePauseAndChangesTheSessionId(): void
    {
        $form = ['email' => self::ADA, 'password' => 'wrong'];
        session_start();
        try {
            $planted = session_id();
            self::assertSame(302, $this->kernelRequest('POST', '/login', [], [], ['password' => self::PASSWORD] + $form)->getStatusCode());
            self::assertNotSame($planted, session_id());
            self::assertFileDoesNotExist((session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $planted);
            self::assertSame($this->ada, $_SESSION['user_id']);

            for ($i = 0; $i < 9; ++$i) {
                self::assertSame(200, $this->kernelRequest('POST', '/login', [], [], $form)->getStatusCode());
            }
            self::assertSame(429, $this->kernelRequest('POST', '/login', [], [], $form)->getStatusCode());
            self::assertSame(429, $this->signIn(self::ADA, self::PASSWORD, '10.0.0.1')->getStatusCode());
            self::assertSame(1, $this->entityManager()->getRepository(AuditLog::class)->count(['action' => 'security.sign_in_paused']));
            for ($i = 0; $i < 9; ++$i) {
                $this->kernelRequest('POST', '/login', [], [], $form);
            }
            $limited = $this->kernelRequest('POST', '/login', [], [], ['email' => 'other@example.test'] + $form);
            self::assertSame('rate_limited', $this->decode((string) $limited->getContent())['code']);
        } finally {
            session_destroy();
            $_SESSION = [];
        }
    }

    public function testOnlyATrustedProxyNamesTheVisitor(): void
    {
        $visitors = function (string $proxies): array {
            $_ENV['TRUSTED_PROXIES'] = $proxies;
            $this->entityManager()->getConnection()->executeStatement('DELETE FROM user_sessions');
            self::assertSame(200, $this->signIn(self::ADA, self::PASSWORD, '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9, 198.51.100.7', 'HTTP_X_FORWARDED_HOST' => 'evil.test'])->getStatusCode());

            return $this->entityManager()->getConnection()->fetchFirstColumn('SELECT ip_address FROM user_sessions');
        };

        self::assertSame(['10.0.0.1'], $visitors(''));
        self::assertSame(['10.0.0.1'], $visitors('192.168.0.0/16'));
        self::assertSame(['198.51.100.7'], $visitors(' 192.168.0.1, 10.0.0.0/8 '), 'What the visitor claims is not believed.');
        for ($i = 0; $i < 21; ++$i) {
            $status = $this->signIn("n{$i}@example.test", 'wrong', '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => '198.51.100.' . $i])->getStatusCode();
        }
        self::assertSame(401, $status, 'Each visitor has a limit of their own.');
    }

    public function testATrustedProxyTellsTheSchemeButNotTheHost(): void
    {
        $forwarded = ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'evil.test'];
        $status = fn (string $origin): int => $this->signIn(self::ADA, self::PASSWORD, '10.0.0.1', $forwarded + ['HTTP_ORIGIN' => $origin])->getStatusCode();

        self::assertSame([200, 200, 403], [$status('http://localhost'), $status('https://localhost'), $status('https://evil.test')]);
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8';
        self::assertSame([403, 200, 403], [$status('http://localhost'), $status('https://localhost'), $status('https://evil.test')]);
    }

    public function testTheHtmlSessionCookieIsProtected(): void
    {
        foreach ([['http', 'test', false], ['https', 'test', true], ['http', 'production', true]] as [$scheme, $environment, $secure]) {
            $_ENV['APP_ENV'] = $environment;
            try {
                $this->kernelRequest('GET', $scheme . '://localhost/login');
                $cookie = session_get_cookie_params();
                self::assertSame([$secure, true, 'Lax'], [$cookie['secure'], $cookie['httponly'], $cookie['samesite']]);
                self::assertSame('1', ini_get('session.use_strict_mode'));
            } finally {
                session_destroy();
                $_SESSION = [];
            }
        }
    }

    public function testEmailsToANewAddressAreLimitedWithoutBlockingPasswordLinks(): void
    {
        $cookies = ['access_token' => $this->accessToken($this->ada)];
        $statuses = [];
        for ($i = 0; $i < 4; ++$i) {
            $statuses[] = $this->jsonRequest('POST', '/api/v1/me/email', [], $cookies, ['email' => 'new@example.test', 'current_password' => self::PASSWORD])->getStatusCode();
        }
        self::assertSame([202, 202, 202, 429], $statuses);
        $this->jsonRequest('POST', '/api/v1/auth/password/forgot', [], [], ['email' => 'new@example.test']);
        self::assertSame(4, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testUploadsAreLimitedForEachPerson(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $middleware = $container->get(UploadRateLimitMiddleware::class);
        $upload = static function (string $userId) use ($middleware): int {
            $request = Request::create('/api/v1/uploads', 'POST');
            $request->attributes->set('auth_user_id', $userId);

            return $middleware->process($request, static fn (): Response => new Response('', 201))->getStatusCode();
        };
        require dirname(__DIR__, 2) . '/config/app.php';
        /** @var \Libok\Framework\Core\Router $router */
        foreach ($router->routes() as $route) {
            self::assertSame(str_ends_with($route['pattern'], '/uploads') && $route['method'] === 'POST', in_array('upload_ratelimit', $route['middleware'], true), $route['pattern']);
        }
        for ($i = 0; $i < 100; ++$i) {
            self::assertSame(201, $upload('ada'));
        }
        self::assertSame(429, $upload('ada'));
        self::assertSame(201, $upload('bob'));
    }

    /** @param array<string, string> $server */
    private function signIn(string $email, string $password, string $address, array $server = []): Response
    {
        return $this->bootApplication()->handle(Request::create(
            '/api/v1/auth/login',
            'POST',
            server: $server + ['REMOTE_ADDR' => $address, 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR),
        ));
    }
}
