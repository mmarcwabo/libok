<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Infrastructure\Services\PasswordService;
use Libok\Infrastructure\Services\TotpService;
use Tests\Framework\KernelTestCase;
use Tests\Framework\PostgreSqlFixtures;
use Tests\Support\Command;

/**
 * Requests in processes of their own that wait for the same account, then go on together.
 */
final class SimultaneousSessionsTest extends KernelTestCase
{
    private const LOCK = 'SELECT 1 FROM users FOR UPDATE';

    private string $resetToken;

    /** @var array<string, string> */
    private array $cookies;

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = $this->ensureSchema();
        $user = new User('Ada', 'ada@example.test', (new PasswordService())->hash('password123'));
        $token = new AccountToken($user, AccountTokenPurpose::PASSWORD_RESET, 'ada@example.test');
        $this->resetToken = $token->issue();
        $fixtures->persist($user);
        $fixtures->persist($token);
        $fixtures->flush();
        $this->cookies = $this->cookiesFrom($this->jsonRequest('POST', '/api/v1/auth/login', [], [], [
            'email' => 'ada@example.test', 'password' => 'password123',
        ]));
    }

    public function testASessionIsRenewedOnce(): void
    {
        $refresh = ['', 'POST', '/api/v1/auth/refresh', '{}', $this->cookies['refresh_token']];

        self::assertEqualsCanonicalizing(['200', '409'], $this->during(self::LOCK, [$refresh, $refresh]));
        self::assertSame(2, $this->rows('refresh_tokens'));
    }

    public function testASessionEndedWhileItIsRenewedIsEnded(): void
    {
        $refresh = ['', 'POST', '/api/v1/auth/refresh', '{}', $this->cookies['refresh_token']];
        $end = [$this->cookies['access_token'], 'DELETE', '/api/v1/me/sessions/' . $this->session(), ''];

        $statuses = $this->during(self::LOCK, [$refresh, $end]);
        self::assertContains($statuses, [['200', '204'], ['401', '204']]);
        self::assertSame(0, $this->rows('user_sessions'));
        self::assertSame(0, $this->rows('refresh_tokens'));
    }

    public function testASignInWithAPasswordReplacedMeanwhileIsRefused(): void
    {
        $login = ['', 'POST', '/api/v1/auth/login', '{"email":"ada@example.test","password":"password123"}'];

        self::assertSame(['401'], $this->during("UPDATE users SET password = 'other'", [$login]));
        self::assertSame(1, $this->rows('user_sessions'));
    }

    public function testAResetLinkUsedTwiceAtOnceWorksOnce(): void
    {
        $reset = ['', 'POST', '/api/v1/auth/password/reset', (string) json_encode(['token' => $this->resetToken, 'password' => 'another-password'])];

        self::assertEqualsCanonicalizing(['200', '404'], $this->during(self::LOCK, [$reset, $reset]));
        self::assertSame(0, $this->rows('user_sessions'));
    }

    public function testATwoFactorCodeUsedTwiceAtOnceWorksOnce(): void
    {
        $secret = $this->startTwoFactor();
        $recoveryCode = $this->confirmTwoFactor($secret)[0];
        $challenge = $this->cookiesFrom($this->jsonRequest('POST', '/api/v1/auth/login', [], [], [
            'email' => 'ada@example.test', 'password' => 'password123',
        ]))['two_factor'];

        PostgreSqlFixtures::connection()->executeStatement('UPDATE user_two_factor SET last_counter = NULL');
        foreach ([(new TotpService())->codeAt($secret, time()), $recoveryCode] as $done => $code) {
            $second = ['', 'POST', '/api/v1/auth/two-factor', (string) json_encode(['two_factor_code' => $code]), '', $challenge];
            self::assertEqualsCanonicalizing(['200', '401'], $this->during(self::LOCK, [$second, $second]));
            self::assertSame(2 + $done, $this->rows('user_sessions'));
        }
    }

    public function testASignInWhileTwoFactorIsTurnedOnLeavesNoSessionWithoutACode(): void
    {
        $code = (new TotpService())->codeAt($this->startTwoFactor(), time());
        $login = ['', 'POST', '/api/v1/auth/login', '{"email":"ada@example.test","password":"password123"}'];
        $confirm = [$this->cookies['access_token'], 'POST', '/api/v1/me/two-factor/confirm', (string) json_encode(['two_factor_code' => $code])];

        self::assertContains($this->during(self::LOCK, [$login, $confirm]), [['200', '200'], ['401', '200']]);
        self::assertSame(1, $this->rows('user_sessions'));
        self::assertSame(1, $this->rows('user_sessions WHERE two_factor_at IS NOT NULL'));
    }

    private function startTwoFactor(): string
    {
        PostgreSqlFixtures::connection()->executeStatement('UPDATE users SET password_set_by_owner = true');
        $response = $this->jsonRequest('POST', '/api/v1/me/two-factor/start', [], $this->cookies, ['current_password' => 'password123']);

        return $this->decode((string) $response->getContent())['data']['secret'];
    }

    /** @return list<string> */
    private function confirmTwoFactor(string $secret): array
    {
        $response = $this->jsonRequest('POST', '/api/v1/me/two-factor/confirm', [], $this->cookies, ['two_factor_code' => (new TotpService())->codeAt($secret, time())]);

        return $this->decode((string) $response->getContent())['data']['recovery_codes'];
    }

    private function session(): string
    {
        return (string) PostgreSqlFixtures::connection()->fetchOne('SELECT id FROM user_sessions');
    }

    private function rows(string $table): int
    {
        return (int) PostgreSqlFixtures::connection()->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    /**
     * @param list<list<string>> $requests arguments of request.php
     * @return list<string> the statuses
     */
    private function during(string $change, array $requests): array
    {
        $admin = PostgreSqlFixtures::connection();
        $admin->beginTransaction();
        $admin->executeStatement($change);
        $finish = [];
        foreach ($requests as $number => $request) {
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
}
