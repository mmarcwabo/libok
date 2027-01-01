<?php

declare(strict_types=1);

namespace Libok\Tests\Unit\Infrastructure;

use Libok\Application\Contracts\MailerInterface;
use Libok\Infrastructure\Mail\InvitationMailer;
use PHPUnit\Framework\TestCase;

final class InvitationMailerTest extends TestCase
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

    public function testTheLinkIsSentAndTheNameIsEscaped(): void
    {
        $_ENV['FRONTEND_URL'] = 'https://app.example.test/';
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('sendNow')->with(
            'x@example.test',
            '',
            self::stringContains('<b>Org</b>'),
            self::logicalAnd(
                self::stringContains('https://app.example.test/invitations/accept#token=secret'),
                self::stringContains('&lt;b&gt;Org&lt;/b&gt;'),
                self::logicalNot(self::stringContains('<b>Org</b>')),
            ),
            self::stringContains('https://app.example.test/invitations/accept#token=secret'),
        );

        (new InvitationMailer($mailer))->sendInvitation('x@example.test', '<b>Org</b>', 'secret', new \DateTimeImmutable());
    }

    public function testNothingIsSentWithoutAnAddressForTheLink(): void
    {
        $_ENV['FRONTEND_URL'] = '';
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendNow');

        $this->expectException(\RuntimeException::class);
        (new InvitationMailer($mailer))->sendInvitation('x@example.test', 'Org', 'secret', new \DateTimeImmutable());
    }
}
