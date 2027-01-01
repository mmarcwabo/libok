<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Mail;

use Libok\Application\Contracts\InvitationMailerInterface;
use Libok\Application\Contracts\MailerInterface;

final class InvitationMailer implements InvitationMailerInterface
{
    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public function sendInvitation(
        string $to,
        string $organizationName,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void {
        $template = new MailerService();
        $address = $template->appUrl();
        if ($address === '') {
            throw new \RuntimeException('FRONTEND_URL is required to send invitations.');
        }
        // After "#": browsers do not send that part to servers, so it stays out of their logs.
        $link = $address . '/invitations/accept#token=' . $token;
        $appName = $template->appName();
        $subject = "Invitation to {$organizationName} on {$appName}";
        $until = $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y, H:i') . ' UTC';
        $name = htmlspecialchars($organizationName, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->mailer->sendNow(
            $to,
            '',
            $subject,
            $template->template($subject, $appName, $address, 'You are invited', <<<BODY
                <p style="margin:0 0 16px">You are invited to join <strong>{$name}</strong>.</p>
                {$template->button('Accept the invitation', $link)}
                <p style="margin:0 0 16px">This link works once, until {$until}. Do not forward it.</p>
                <p style="margin:0">If you did not expect this invitation, ignore this email.</p>
            BODY),
            "You are invited to join {$organizationName}.\n\n{$link}\n\n"
                . "This link works once, until {$until}. Do not forward it.\n"
                . 'If you did not expect this invitation, ignore this email.',
        );
    }
}
