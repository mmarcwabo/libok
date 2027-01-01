<?php

declare(strict_types=1);

namespace Libok\Tests\Unit\Infrastructure;

use Libok\Application\Contracts\MailerInterface;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Infrastructure\Mail\AccountMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountMailerTest extends TestCase
{
    private ?string $frontend = null;

    protected function setUp(): void
    {
        $this->frontend = $_ENV['FRONTEND_URL'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->frontend === null) {
            unset($_ENV['FRONTEND_URL']);
        } else {
            $_ENV['FRONTEND_URL'] = $this->frontend;
        }
    }

    /** @return iterable<string, array{AccountTokenPurpose, string}> */
    public static function pages(): iterable
    {
        yield 'reset' => [AccountTokenPurpose::PASSWORD_RESET, '/password/reset'];
        yield 'sign-up' => [AccountTokenPurpose::EMAIL_CONFIRMATION, '/email/confirm'];
        yield 'change' => [AccountTokenPurpose::EMAIL_CHANGE, '/account/email'];
    }

    #[DataProvider('pages')]
    public function testEachLinkOpensItsPage(AccountTokenPurpose $purpose, string $page): void
    {
        $_ENV['FRONTEND_URL'] = 'https://app.example.test/';
        $link = self::stringContains('https://app.example.test' . $page . '#token=secret');
        $until = self::stringContains('2 January 2027, 10:00 UTC');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('sendNow')
            ->with('x@example.test', 'Ada', self::anything(), self::logicalAnd($link, $until), self::logicalAnd($link, $until));

        (new AccountMailer($mailer))->sendLink($purpose, 'x@example.test', 'Ada', 'secret', new \DateTimeImmutable('2027-01-02 12:00:00+02:00'));
    }

    public function testNothingIsSentWithoutAnAddressForTheLink(): void
    {
        $_ENV['FRONTEND_URL'] = '';
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendNow');

        $this->expectException(\RuntimeException::class);
        (new AccountMailer($mailer))->sendLink(AccountTokenPurpose::PASSWORD_RESET, 'x@example.test', 'Ada', 'secret', new \DateTimeImmutable());
    }

    public function testTheNoticeHoldsNoLink(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('sendNow')
            ->with('old@example.test', 'Ada', self::anything(), self::anything(), self::logicalNot(self::stringContains('token')));

        (new AccountMailer($mailer))->sendEmailChanged('old@example.test', 'Ada');
    }
}
