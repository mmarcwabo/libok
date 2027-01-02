<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Mail;

use Libok\Application\Contracts\AccountMailerInterface;
use Libok\Application\Contracts\MailerInterface;
use Libok\Domain\Enums\AccountTokenPurpose;

final class AccountMailer implements AccountMailerInterface
{
    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public function sendLink(
        AccountTokenPurpose $purpose,
        string $to,
        string $name,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void {
        $address = (new MailerService())->appUrl();
        if ($address === '') {
            throw new \RuntimeException('FRONTEND_URL is required to send account links.');
        }
        [$page, $heading, $text, $button, $otherwise] = match ($purpose) {
            AccountTokenPurpose::PASSWORD_RESET => [
                '/password/reset', 'Choose a new password', 'Someone asked for a new password for your account.',
                'Choose a new password', 'If it was not you, ignore this email: your password stays the same.',
            ],
            AccountTokenPurpose::EMAIL_CONFIRMATION => [
                '/email/confirm', 'Confirm your email', 'An account was created with this email address.',
                'Confirm my email', 'If it was not you, do not open the link: the account cannot be used without it.',
            ],
            AccountTokenPurpose::EMAIL_CHANGE => [
                '/account/email', 'Confirm your new email', 'This address was given as the new email of an account.',
                'Confirm my new email', 'If it was not you, ignore this email.',
            ],
        };
        $until = $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y, H:i') . ' UTC';
        $this->send($to, $name, $heading, [$text], [
            "This link works once, until {$until}. Do not forward it.",
            $otherwise,
            // After "#": browsers do not send that part to servers, so it stays out of their logs.
        ], $button, $address . $page . '#token=' . $token);
    }

    public function sendEmailChanged(string $to, string $name): void
    {
        $this->send($to, $name, 'Your email was changed', [
            'The email address of your account was changed. This address no longer belongs to it.',
            'If it was not you, contact the support of this service at once.',
        ]);
    }

    public function sendTwoFactorChanged(string $to, string $name, bool $isOn): void
    {
        $state = $isOn ? 'on' : 'off';
        $this->send($to, $name, "Two-factor sign-in is {$state}", [
            "Two-factor sign-in was turned {$state} for your account.",
            'If it was not you, choose a new password and contact the support of this service at once.',
        ]);
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    private function send(string $to, string $name, string $heading, array $before, array $after = [], string $button = '', string $link = ''): void
    {
        $template = new MailerService();
        $subject = $heading . ' - ' . $template->appName();
        $html = static fn (array $lines): string => implode('', array_map(
            static fn (string $line): string => '<p style="margin:0 0 16px">' . htmlspecialchars($line, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>',
            $lines,
        ));
        $this->mailer->sendNow(
            $to,
            $name,
            $subject,
            $template->template(
                $subject,
                $template->appName(),
                $template->appUrl(),
                $heading,
                $html($before) . ($link === '' ? '' : $template->button($button, $link)) . $html($after),
            ),
            implode("\n\n", [...$before, ...($link === '' ? [] : [$link]), ...$after]),
        );
    }
}
