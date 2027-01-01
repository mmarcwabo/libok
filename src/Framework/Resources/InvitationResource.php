<?php

declare(strict_types=1);

namespace Libok\Framework\Resources;

use Libok\Domain\Entities\OrganizationInvitation;

final class InvitationResource
{
    /**
     * @return array<string, string|bool|null>
     */
    public static function toArray(OrganizationInvitation $invitation): array
    {
        return [
            'id' => $invitation->getId(),
            'email' => $invitation->getEmail(),
            'organization_role' => $invitation->getRole()->value,
            'organization_role_id' => $invitation->getRoleId(),
            'invited_by' => $invitation->getInvitedBy()->getId(),
            'expired' => $invitation->isExpired(),
            'created_at' => $invitation->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'sent_at' => $invitation->getSentAt()?->format(\DateTimeInterface::ATOM),
            'expires_at' => $invitation->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
