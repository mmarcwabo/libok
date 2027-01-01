<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Application\Contracts\RateLimiterInterface;
use Libok\Domain\Entities\OrganizationInvitation;

/**
 * Asks the worker for the email. The worker makes the token, so the outbox never holds it.
 */
final class InvitationMailing
{
    public const EVENT = 'invitation.requested';

    private const DAY = 86400;
    private const PER_ORGANIZATION = 200;
    private const PER_EMAIL = 5;

    public function __construct(
        private readonly OutboxWriterInterface $outbox,
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    /**
     * @throws TooManyInvitationsException
     */
    public function request(OrganizationInvitation $invitation): void
    {
        $organizationId = (string) $invitation->getOrganizationId();
        foreach ([
            "invitations:{$organizationId}:{$invitation->getEmail()}" => self::PER_EMAIL,
            "invitations:{$organizationId}" => self::PER_ORGANIZATION,
        ] as $key => $limit) {
            $result = $this->limiter->consume($key, $limit, self::DAY);
            if (!$result->allowed) {
                throw new TooManyInvitationsException($result->retryAfter);
            }
        }
        $this->outbox->append(
            self::EVENT,
            ['invitation_id' => $invitation->getId(), 'mailing_id' => $invitation->getMailingId()],
            $invitation->getId(),
            $organizationId,
        );
    }
}
