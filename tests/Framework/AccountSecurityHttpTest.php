<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\DBAL\Types\Types;
use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Application\Contracts\MailerInterface;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Entities\AuditLog;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Enums\MembershipRole;
use Libok\Infrastructure\Queue\OutboxPublisher;
use Libok\Infrastructure\Services\JwtService;
use Libok\Infrastructure\Services\PasswordService;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordingAccountMailer;
use Tests\Support\RecordingMailer;

/**
 * Passwords, emails and sessions of one's own account.
 */
final class AccountSecurityHttpTest extends KernelTestCase
{
    private const ADA = 'ada@example.test';
    private const PASSWORD = 'password123';
    private const NEW_PASSWORD = 'another-password';

    private RecordingAccountMailer $mailer;
    private RecordingMailer $welcome;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureSchema();
        $this->mailer = new RecordingAccountMailer();
        $this->welcome = new RecordingMailer();
    }

    public function testASignUpMustConfirmItsEmailBeforeSigningIn(): void
    {
        $this->register();
        self::assertSame([401, 'auth.invalid_credentials'], $this->outcome($this->login(self::ADA, 'wrong-password')));
        $refused = $this->login();
        self::assertSame([403, 'auth.email_not_confirmed'], $this->outcome($refused));
        self::assertSame([], $this->cookiesFrom($refused));
        self::assertSame(0, $this->rows(UserSession::class));

        $token = $this->nextLink(AccountTokenPurpose::EMAIL_CONFIRMATION, self::ADA);
        self::assertSame([AccountToken::hash($token)], $this->column('SELECT token_hash FROM account_tokens'));
        $confirmed = $this->post('/auth/email/confirm', ['token' => $token]);
        self::assertSame(200, $confirmed->getStatusCode());
        self::assertSame([], $this->cookiesFrom($confirmed), 'The link must not sign anyone in.');
        self::assertSame([], $this->welcome->welcome, 'The account was not ready before.');
        $this->work();
        self::assertSame([self::ADA], array_column($this->welcome->welcome, 'to'));
        self::assertSame(200, $this->login()->getStatusCode());
        self::assertSame([404, 'account.link_unusable'], $this->outcome($this->post('/auth/email/confirm', ['token' => $token])));

        // Nothing left to confirm.
        self::assertSame(202, $this->post('/auth/email/resend', ['email' => self::ADA])->getStatusCode());
        $this->work();
        self::assertSame([], $this->mailer->links);
    }

    public function testTheConfirmationCanBeSentAgainAndReplacesTheLinkBefore(): void
    {
        $this->register();
        $first = $this->nextLink(AccountTokenPurpose::EMAIL_CONFIRMATION, self::ADA);
        self::assertSame(202, $this->post('/auth/email/resend', ['email' => ' ADA@example.test '])->getStatusCode());
        $second = $this->nextLink(AccountTokenPurpose::EMAIL_CONFIRMATION, self::ADA);

        self::assertSame(404, $this->post('/auth/email/confirm', ['token' => $first])->getStatusCode());
        self::assertSame(200, $this->post('/auth/email/confirm', ['token' => $second])->getStatusCode());
    }

    public function testAForgottenPasswordIsReplacedOnceAndEndsEverySession(): void
    {
        $this->account();
        $phone = $this->signIn();
        $laptop = $this->signIn();
        $token = $this->forgotten();

        self::assertSame(400, $this->reset($token, 'short')->getStatusCode(), 'The link still works after that.');
        $done = $this->reset($token);
        self::assertSame(200, $done->getStatusCode());
        self::assertSame([], $this->cookiesFrom($done));

        foreach ([$phone, $laptop] as $cookies) {
            self::assertSame(401, $this->me($cookies));
            self::assertSame(401, $this->refresh($cookies)->getStatusCode());
        }
        self::assertSame(401, $this->login()->getStatusCode());
        self::assertSame(200, $this->login(self::ADA, self::NEW_PASSWORD)->getStatusCode());
        self::assertSame(404, $this->reset($token)->getStatusCode(), 'Used twice.');
        self::assertNotNull($this->entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'api.account.password_reset', 'userId' => $this->user()->getId()]));
    }

    public function testTheAnswerDoesNotSayWhetherAnAccountExists(): void
    {
        $this->account();
        $answers = [];
        foreach ([self::ADA, 'nobody@example.test'] as $email) {
            foreach (['/auth/password/forgot', '/auth/email/resend'] as $path) {
                $response = $this->post($path, ['email' => $email]);
                $answers[$path][] = [$response->getStatusCode(), $response->getContent()];
            }
            $events[] = count($this->entityManager()->getRepository(OutboxEvent::class)->findAll());
        }
        foreach ($answers as [$known, $unknown]) {
            self::assertSame(202, $known[0]);
            self::assertSame($known, $unknown);
        }
        self::assertSame([2, 4], $events, 'The same work is done.');
        $this->work();
        self::assertSame([self::ADA], array_column($this->mailer->links, 'to'));
        self::assertSame(1, $this->rows(AccountToken::class));
    }

    public function testAResetAlsoConfirmsTheEmail(): void
    {
        // Someone else signed up with this address. Its owner takes it back.
        $this->register();
        $this->reset($this->forgotten());

        self::assertSame(401, $this->login()->getStatusCode());
        self::assertSame(200, $this->login(self::ADA, self::NEW_PASSWORD)->getStatusCode());
    }

    public function testALinkIsRefusedWhenItIsOldReplacedExpiredOrForSomethingElse(): void
    {
        $this->register();
        $confirmation = $this->nextLink(AccountTokenPurpose::EMAIL_CONFIRMATION, self::ADA);
        self::assertSame(404, $this->reset($confirmation)->getStatusCode());
        $replaced = $this->forgotten();
        $token = $this->forgotten();
        self::assertSame(404, $this->post('/auth/email/confirm', ['token' => $token])->getStatusCode());
        foreach ([$replaced, '', 'x', str_repeat('x', 43), $token . "\n", ['x']] as $wrong) {
            self::assertContains($this->reset($wrong)->getStatusCode(), [400, 404]);
        }

        $valid = $this->column('SELECT expires_at FROM account_tokens WHERE purpose = ?', ['password_reset'])[0];
        $minutes = ((new \DateTimeImmutable($valid))->getTimestamp() - time()) / 60;
        self::assertEqualsWithDelta(60, $minutes, 2);
        $this->entityManager()->getConnection()->executeStatement('UPDATE account_tokens SET expires_at = ?', [new \DateTimeImmutable('-1 second')], [Types::DATETIMETZ_IMMUTABLE]);
        self::assertSame(404, $this->reset($token)->getStatusCode());
        self::assertSame(404, $this->post('/auth/email/confirm', ['token' => $confirmation])->getStatusCode());
    }

    public function testASuspendedAccountGetsNoLinkAndCannotUseOne(): void
    {
        $this->account();
        $token = $this->forgotten();
        $this->entityManager()->getConnection()->update('users', ['status' => User::STATUS_SUSPENDED], ['email' => self::ADA]);

        self::assertSame(404, $this->reset($token)->getStatusCode());
        $this->post('/auth/password/forgot', ['email' => self::ADA]);
        $this->work();
        self::assertSame([], $this->mailer->links);
    }

    public function testChangingThePasswordNeedsTheCurrentOneAndEndsTheOtherSessions(): void
    {
        $this->account();
        $here = $this->signIn();
        $elsewhere = $this->signIn();
        $link = $this->forgotten();

        $body = ['current_password' => 'wrong-password', 'password' => self::NEW_PASSWORD];
        self::assertSame([403, 'account.wrong_password'], $this->outcome($this->post('/me/password', $body, $here)));
        self::assertSame(200, $this->me($elsewhere));
        $body['current_password'] = self::PASSWORD;
        self::assertSame(401, $this->post('/me/password', $body)->getStatusCode());
        self::assertSame(400, $this->post('/me/password', ['password' => 'short'] + $body, $here)->getStatusCode());
        self::assertSame(200, $this->post('/me/password', $body, $here)->getStatusCode());

        self::assertSame(200, $this->me($here));
        self::assertSame(200, $this->refresh($here)->getStatusCode());
        self::assertSame(401, $this->me($elsewhere));
        self::assertSame(401, $this->refresh($elsewhere)->getStatusCode());
        self::assertSame(401, $this->login()->getStatusCode());
        self::assertSame(200, $this->login(self::ADA, self::NEW_PASSWORD)->getStatusCode());
        self::assertSame(404, $this->reset($link)->getStatusCode(), 'Asked for before the change.');
    }

    public function testTheCurrentPasswordCannotBeGuessedFromManyAddresses(): void
    {
        $this->account();
        $here = $this->signIn();
        $statuses = [];
        for ($i = 0; $i < 6; ++$i) {
            // Two routes, and two prefixes of each: every one has a limit of its own.
            $statuses[] = $this->post('/me/password', ['current_password' => 'wrong-' . $i, 'password' => self::NEW_PASSWORD], $here)->getStatusCode();
            $statuses[] = $this->post('/me/email', ['current_password' => 'wrong-' . $i, 'email' => 'new@example.test'], $here)->getStatusCode();
        }

        self::assertSame([...array_fill(0, 10, 403), 429, 429], $statuses);
    }

    public function testAnEmailChangesOnceTheNewAddressIsConfirmed(): void
    {
        $this->account();
        $here = $this->signIn();
        $resetToPrevious = $this->forgotten();
        $body = ['email' => 'New@example.test', 'current_password' => self::PASSWORD];
        self::assertSame(401, $this->post('/me/email', $body)->getStatusCode());
        self::assertSame(403, $this->post('/me/email', ['current_password' => 'wrong'] + $body, $here)->getStatusCode());
        self::assertSame(400, $this->post('/me/email', ['email' => self::ADA] + $body, $here)->getStatusCode());
        self::assertSame(400, $this->post('/me/email', ['email' => 'x'] + $body, $here)->getStatusCode());
        self::assertSame(202, $this->post('/me/email', $body, $here)->getStatusCode());
        $token = $this->nextLink(AccountTokenPurpose::EMAIL_CHANGE, 'new@example.test');
        self::assertSame(200, $this->login()->getStatusCode(), 'Nothing changes before the confirmation.');

        // A mistyped address must not give the account to whoever reads it.
        $this->account('bob@example.test');
        $bob = $this->signIn('bob@example.test');
        self::assertSame(401, $this->post('/me/email/confirm', ['token' => $token])->getStatusCode());
        self::assertSame(404, $this->post('/me/email/confirm', ['token' => $token], $bob)->getStatusCode());
        self::assertSame(404, $this->post('/auth/email/confirm', ['token' => $token])->getStatusCode());
        self::assertSame(404, $this->reset($token)->getStatusCode());

        self::assertSame(200, $this->post('/me/email/confirm', ['token' => $token], $here)->getStatusCode());
        self::assertSame(404, $this->post('/me/email/confirm', ['token' => $token], $here)->getStatusCode());
        self::assertSame('new@example.test', $this->decode((string) $this->get('/me', $here)->getContent())['data']['email']);
        self::assertSame(404, $this->reset($resetToPrevious)->getStatusCode(), 'The previous address has no more power.');
        self::assertSame(401, $this->login()->getStatusCode());
        $this->work();
        self::assertSame([self::ADA], $this->mailer->notices);
    }

    public function testAnEmailTakenBeforeOrMeanwhileIsRefused(): void
    {
        $this->account();
        $this->account('bob@example.test');
        $here = $this->signIn();
        $ask = fn (string $email): Response => $this->post('/me/email', ['email' => $email, 'current_password' => self::PASSWORD], $here);
        self::assertSame(409, $ask('bob@example.test')->getStatusCode());
        $ask('carol@example.test');
        $token = $this->nextLink(AccountTokenPurpose::EMAIL_CHANGE, 'carol@example.test');
        $this->register('carol@example.test');

        self::assertSame(409, $this->post('/me/email/confirm', ['token' => $token], $here)->getStatusCode());
        self::assertSame(200, $this->login()->getStatusCode());
    }

    public function testANewerRequestOrAResetCancelsAChangeOfEmail(): void
    {
        $this->account();
        $here = $this->signIn();
        foreach (['first@example.test', 'second@example.test'] as $email) {
            self::assertSame(202, $this->post('/me/email', ['email' => $email, 'current_password' => self::PASSWORD], $here)->getStatusCode());
        }
        $this->nextLink(AccountTokenPurpose::EMAIL_CHANGE, 'second@example.test');
        $this->post('/me/email', ['email' => 'third@example.test', 'current_password' => self::PASSWORD], $here);
        $reset = $this->forgotten('third@example.test');
        $this->reset($reset);

        self::assertSame(['password_reset' => 0, 'email_change' => 0], [
            'password_reset' => $this->countTokens('password_reset'),
            'email_change' => $this->countTokens('email_change'),
        ]);
        self::assertSame(self::ADA, $this->user()->getEmail());
    }

    public function testSessionsAreListedAndEndedAtOnce(): void
    {
        $this->account();
        $this->account('bob@example.test');
        $bob = $this->signIn('bob@example.test');
        $phone = $this->signIn(self::ADA, ['User-Agent' => "Phone\xff " . str_repeat('é', 300)]);
        $laptop = $this->signIn(self::ADA, ['User-Agent' => 'Laptop']);

        $sessions = $this->sessions($laptop);
        self::assertCount(2, $sessions);
        $byDevice = array_column($sessions, null, 'user_agent');
        self::assertSame(['Laptop', true, '127.0.0.1'], [$byDevice['Laptop']['user_agent'], $byDevice['Laptop']['current'], $byDevice['Laptop']['ip_address']]);
        [$other] = array_values(array_filter($sessions, static fn (array $s): bool => !$s['current']));
        self::assertStringStartsWith('Phone', $other['user_agent']);
        self::assertSame(255, mb_strlen($other['user_agent']));

        foreach ([$this->sessions($bob)[0]['id'], Uuid::uuid4()->toString(), 'x', '%ff'] as $notMine) {
            self::assertSame(404, $this->delete('/me/sessions/' . $notMine, $laptop)->getStatusCode());
        }
        self::assertSame(204, $this->delete('/me/sessions/' . $other['id'], $laptop)->getStatusCode());
        self::assertSame(401, $this->me($phone));
        self::assertSame(401, $this->refresh($phone)->getStatusCode());
        self::assertSame(200, $this->me($laptop));

        $tablet = $this->signIn();
        self::assertSame(204, $this->delete('/me/sessions', $laptop)->getStatusCode());
        self::assertSame([401, 200, 200], [$this->me($tablet), $this->me($laptop), $this->me($bob)]);
        self::assertSame(204, $this->delete('/me/sessions/' . $this->sessions($laptop)[0]['id'], $laptop)->getStatusCode());
        self::assertSame(401, $this->me($laptop));
    }

    public function testASessionStaysTheSameWhenItIsRenewed(): void
    {
        $this->account();
        $first = $this->signIn();
        $id = $this->sessions($first)[0]['id'];
        $second = $this->cookiesFrom($this->refresh($first));

        self::assertSame([$id], array_column($this->sessions($second), 'id'));
        self::assertSame(200, $this->me($first), 'The access token before is still good.');
        $this->delete('/me/sessions/' . $id, $second);
        self::assertSame([401, 401], [$this->me($first), $this->me($second)]);
    }

    public function testATokenUsedTwiceEndsTheSessionForBoth(): void
    {
        $this->account();
        $other = $this->signIn();
        $stolen = $this->signIn();
        $renewed = $this->cookiesFrom($this->refresh($stolen));

        // Two tabs at the same moment: refused, but nobody is signed out.
        $tab = $this->refresh($stolen);
        self::assertSame([409, 'auth.session_just_renewed'], $this->outcome($tab));
        self::assertSame([], $tab->headers->all('set-cookie'));
        self::assertSame(200, $this->me($renewed));

        $this->entityManager()->getConnection()->executeStatement('UPDATE refresh_tokens SET revoked_at = ? WHERE revoked_at IS NOT NULL', [new \DateTimeImmutable('-11 seconds')], [Types::DATETIMETZ_IMMUTABLE]);
        self::assertSame(401, $this->refresh($stolen)->getStatusCode());
        self::assertSame(401, $this->me($renewed));
        self::assertSame(401, $this->refresh($renewed)->getStatusCode());
        self::assertSame(200, $this->me($other), 'Other sessions go on.');
        $this->entityManager()->clear();
        $entry = $this->entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'security.session_token_reused']);
        self::assertSame($this->user()->getId(), $entry?->getUserId());
    }

    public function testSigningOutEndsTheAccessTokenToo(): void
    {
        $this->account();
        $cookies = $this->signIn();

        self::assertSame(200, $this->post('/auth/logout', [], $cookies)->getStatusCode());
        self::assertSame(401, $this->me($cookies));
        self::assertSame(0, $this->rows(UserSession::class));
    }

    public function testAnAccessTokenNeedsALiveSessionOfItsOwner(): void
    {
        $this->account();
        $this->account('bob@example.test');
        $jwt = new JwtService();
        $ada = $this->user()->getId();
        $bobsSession = $this->sessions($this->signIn('bob@example.test'))[0]['id'];
        foreach ([[], ['sid' => null], ['sid' => ['x']], ['sid' => Uuid::uuid4()->toString()], ['sid' => $bobsSession]] as $claims) {
            self::assertSame(401, $this->me(['access_token' => $jwt->issueAccessToken($ada, [], $claims)]), (string) json_encode($claims));
        }

        $cookies = $this->signIn();
        $this->entityManager()->getConnection()->executeStatement('UPDATE user_sessions SET expires_at = ?', [new \DateTimeImmutable('-1 second')], [Types::DATETIMETZ_IMMUTABLE]);
        self::assertSame(401, $this->me($cookies));
        self::assertSame(401, $this->refresh($cookies)->getStatusCode());
        $this->signIn();
        self::assertSame(2, $this->rows(UserSession::class), 'Signing in removes expired sessions of the account.');
    }

    #[DataProvider('passwordsChosenByAnother')]
    public function testSomeoneElsesPasswordDoesNotOpenAnotherOrganization(bool $changedWhileSignedIn): void
    {
        $organization = $this->organizationWithOwner('a', 'owner@example.test');
        $owner = ['access_token' => $this->accessToken($this->user('owner@example.test')->getId())];
        $created = $this->post('/users', ['name' => 'Ada', 'email' => self::ADA, 'password' => self::PASSWORD], $owner);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $cookies = $this->signIn();
        if ($changedWhileSignedIn) {
            self::assertSame(200, $this->post('/me/password', ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD], $cookies)->getStatusCode());
        }
        $token = $this->invitationTo('b', 'b-owner@example.test');

        self::assertSame([403, 'invitation.own_password_required'], $this->outcome($this->post('/invitations/accept', ['token' => $token], $cookies)));
        $this->reset($this->forgotten());
        $accepted = $this->post('/invitations/accept', ['token' => $token], $this->signIn(self::ADA, [], self::NEW_PASSWORD));
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getContent());
        self::assertNotSame($organization, $this->decode((string) $accepted->getContent())['data']['organization']['id']);
    }

    /** @return iterable<string, array{bool}> */
    public static function passwordsChosenByAnother(): iterable
    {
        yield 'as given' => [false];
        yield 'changed by whoever knows it' => [true];
    }

    public function testSomeoneElsesPasswordDoesNotMoveAnAccountToAnotherAddress(): void
    {
        $this->account();
        $this->entityManager()->getConnection()->update('users', ['password_set_by_owner' => 0], ['email' => self::ADA]);
        $ask = fn (array $cookies, string $password): Response => $this->post('/me/email', ['email' => 'new@example.test', 'current_password' => $password], $cookies);

        self::assertSame([403, 'account.own_password_required'], $this->outcome($ask($this->signIn(), self::PASSWORD)));
        $this->reset($this->forgotten());
        self::assertSame(202, $ask($this->signIn(self::ADA, [], self::NEW_PASSWORD), self::NEW_PASSWORD)->getStatusCode());
    }

    public function testANewAddressDoesNotShowWhoChoseThePassword(): void
    {
        $this->account('handed-over@example.test');
        $cookies = $this->signIn('handed-over@example.test');
        $this->post('/me/email', ['email' => self::ADA, 'current_password' => self::PASSWORD], $cookies);
        $link = $this->nextLink(AccountTokenPurpose::EMAIL_CHANGE, self::ADA);
        self::assertSame(200, $this->post('/me/email/confirm', ['token' => $link], $cookies)->getStatusCode());
        $token = $this->invitationTo('b', 'b-owner@example.test');

        self::assertSame([403, 'invitation.own_password_required'], $this->outcome($this->post('/invitations/accept', ['token' => $token], $cookies)));
    }

    public function testAPasswordThatCannotBeStoredIsRefused(): void
    {
        $this->account();
        self::assertSame(400, $this->reset($this->forgotten(), "abcdefgh\0x")->getStatusCode());
        self::assertSame(400, $this->post('/me/password', ['current_password' => self::PASSWORD, 'password' => "abcdefgh\0x"], $this->signIn())->getStatusCode());
        self::assertSame(400, $this->post('/auth/register', ['name' => 'x', 'email' => 'x@example.test', 'password' => "abcdefgh\0x"])->getStatusCode());
    }

    public function testOnlyTheOwnerChangesAnEmail(): void
    {
        $this->organizationWithOwner('a', 'owner@example.test');
        $owner = ['access_token' => $this->accessToken($this->user('owner@example.test')->getId())];
        $created = $this->post('/users', ['name' => 'Ada', 'email' => self::ADA, 'password' => self::PASSWORD], $owner);
        $path = '/api/v1/users/' . $this->decode((string) $created->getContent())['data']['id'];
        $this->account('platform@example.test');
        $this->entityManager()->getConnection()->update('users', ['roles' => '["super_admin"]'], ['email' => 'platform@example.test']);
        foreach ([$owner, $this->signIn('platform@example.test')] as $number => $cookies) {
            self::assertSame(403, $this->jsonRequest('PATCH', $path, [], $cookies, ['name' => 'Ada', 'email' => 'mine@example.test'])->getStatusCode());
            self::assertSame(200, $this->jsonRequest('PATCH', $path, [], $cookies, ['name' => 'Ada ' . $number])->getStatusCode());
            self::assertSame(200, $this->jsonRequest('PATCH', $path, [], $cookies, ['name' => 'Ada', 'email' => 'ADA@example.test'])->getStatusCode());
        }
        self::assertSame(self::ADA, $this->user()->getEmail());
    }

    public function testRegistrationAndLinksAreLimited(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(202, $this->post('/auth/password/forgot', ['email' => self::ADA])->getStatusCode(), 'The limit is not told.');
        }
        self::assertSame(3, $this->rows(OutboxEvent::class));
        $statuses = [];
        for ($i = 0; $i < 11; ++$i) {
            $statuses[] = $this->post('/auth/register', ['name' => 'x', 'email' => "n{$i}@example.test", 'password' => self::PASSWORD])->getStatusCode();
        }
        self::assertSame([...array_fill(0, 10, 201), 429], $statuses);
    }

    public function testTheHtmlSignInFollowsTheSameRules(): void
    {
        $form = ['email' => self::ADA, 'password' => self::PASSWORD];
        $this->register();
        session_start();
        try {
            $_SESSION = [];
            self::assertSame(200, $this->kernelRequest('POST', '/login', [], [], $form)->getStatusCode());
            self::assertSame([], $_SESSION);
            $this->confirmEmail(self::ADA);
            $this->entityManager()->getConnection()->update('users', ['roles' => '["super_admin"]'], ['email' => self::ADA]);
            self::assertSame(302, $this->kernelRequest('POST', '/login', [], [], $form)->getStatusCode());
            self::assertSame(200, $this->kernelRequest('GET', '/users')->getStatusCode());
            $signedIn = $_SESSION;
            $this->reset($this->forgotten());
            self::assertSame(302, $this->kernelRequest('GET', '/users')->getStatusCode());

            $this->kernelRequest('POST', '/login', [], [], ['password' => self::NEW_PASSWORD] + $form);
            self::assertNotSame($signedIn['session_id'], $_SESSION['session_id']);
            $this->kernelRequest('GET', '/logout');
            self::assertSame(0, $this->rows(UserSession::class));
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            $_SESSION = [];
        }
    }

    private function register(string $email = self::ADA): void
    {
        self::assertSame(201, $this->post('/auth/register', ['name' => 'Ada', 'email' => $email, 'password' => self::PASSWORD])->getStatusCode());
    }

    /** An account that can sign in, with a password of its own. */
    private function account(string $email = self::ADA): void
    {
        $user = new User('Ada', $email, (new PasswordService())->hash(self::PASSWORD));
        $user->markPasswordSetByOwner();
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();
    }

    private function organizationWithOwner(string $slug, string $email): string
    {
        $this->account($email);
        $entityManager = $this->entityManager();
        $organization = new Organization('Org ' . $slug, $slug);
        $entityManager->persist($organization);
        $entityManager->flush();
        $entityManager->clear();
        $this->addMembership($organization->getId(), $email, MembershipRole::OWNER);

        return $organization->getId();
    }

    private function invitationTo(string $slug, string $ownerEmail): string
    {
        $organization = $this->organizationWithOwner($slug, $ownerEmail);
        $entityManager = $this->entityManager();
        $owner = $entityManager->getRepository(User::class)->findOneBy(['email' => $ownerEmail]);
        self::assertInstanceOf(User::class, $owner);
        $invitation = new OrganizationInvitation($organization, self::ADA, MembershipRole::MEMBER, $owner);
        $token = $invitation->issueToken();
        $entityManager->persist($invitation);
        $entityManager->flush();
        $entityManager->clear();

        return $token;
    }

    private function user(string $email = self::ADA): User
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function login(string $email = self::ADA, string $password = self::PASSWORD): Response
    {
        // Each test signs in often: the limit has a test of its own.
        $this->clearRateLimitCache();

        return $this->post('/auth/login', ['email' => $email, 'password' => $password]);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function signIn(string $email = self::ADA, array $headers = [], string $password = self::PASSWORD): array
    {
        $response = $this->jsonRequest('POST', '/api/v1/auth/login', $headers, [], ['email' => $email, 'password' => $password]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->cookiesFrom($response);
    }

    /**
     * Asks for a password link for Ada and returns its token.
     */
    private function forgotten(string $alsoAskedFor = ''): string
    {
        self::assertSame(202, $this->post('/auth/password/forgot', ['email' => self::ADA])->getStatusCode());
        $this->work();
        $links = array_column($this->mailer->links, 'token', 'to');
        $this->mailer->links = [];
        self::assertSame(array_values(array_filter([$alsoAskedFor, self::ADA])), array_keys($links));

        return $links[self::ADA];
    }

    private function reset(mixed $token, string $password = self::NEW_PASSWORD): Response
    {
        return $this->post('/auth/password/reset', ['token' => $token, 'password' => $password]);
    }

    private function nextLink(AccountTokenPurpose $purpose, string $to): string
    {
        $this->work();
        $links = $this->mailer->links;
        $this->mailer->links = [];
        self::assertSame([[$purpose, $to]], array_map(static fn (array $link): array => [$link['purpose'], $link['to']], $links));

        return $links[0]['token'];
    }

    private function work(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        $container->set(AccountMailerInterface::class, $this->mailer);
        $container->set(MailerInterface::class, $this->welcome);
        $publisher = $container->get(OutboxPublisher::class);
        while ($publisher->publishOne()) {
        }
        $this->entityManager()->clear();
        foreach ($this->entityManager()->getRepository(OutboxEvent::class)->findAll() as $event) {
            self::assertSame(OutboxEvent::STATUS_PUBLISHED, $event->getStatus(), $event->getType());
            foreach ($this->mailer->links as $link) {
                self::assertStringNotContainsString($link['token'], (string) json_encode($event->getPayload()));
            }
        }
    }

    /** @param array<string, string> $cookies */
    private function me(array $cookies): int
    {
        return $this->get('/me', $cookies)->getStatusCode();
    }

    /** @param array<string, string> $cookies */
    private function refresh(array $cookies): Response
    {
        return $this->post('/auth/refresh', [], $cookies);
    }

    /**
     * @param array<string, string> $cookies
     * @return list<array<string, mixed>>
     */
    private function sessions(array $cookies): array
    {
        $response = $this->get('/me/sessions', $cookies);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode((string) $response->getContent())['data'];
    }

    /** @param array<string, string> $cookies */
    private function get(string $path, array $cookies): Response
    {
        return $this->jsonRequest('GET', '/api/v1' . $path, [], $cookies);
    }

    /** @param array<string, string> $cookies */
    private function delete(string $path, array $cookies): Response
    {
        return $this->jsonRequest('DELETE', '/api/v1' . $path, [], $cookies);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $cookies
     */
    private function post(string $path, array $json, array $cookies = []): Response
    {
        return $this->jsonRequest('POST', '/api/v1' . $path, [], $cookies, $json);
    }

    /** @return array{int, string} */
    private function outcome(Response $response): array
    {
        return [$response->getStatusCode(), $this->decode((string) $response->getContent())['code'] ?? ''];
    }

    /** @param class-string $entity */
    private function rows(string $entity): int
    {
        return $this->entityManager()->getRepository($entity)->count([]);
    }

    private function countTokens(string $purpose): int
    {
        return count($this->column('SELECT id FROM account_tokens WHERE purpose = ?', [$purpose]));
    }

    /**
     * @param list<string> $parameters
     * @return list<mixed>
     */
    private function column(string $sql, array $parameters = []): array
    {
        return $this->entityManager()->getConnection()->fetchFirstColumn($sql, $parameters);
    }
}
