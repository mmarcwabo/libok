<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\InvitationMailerInterface;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;

/**
 * Run by the worker, in the organization of the invitation.
 */
final class SendInvitationUseCase
{
    public function __construct(
        private readonly OrganizationInvitationRepositoryInterface $invitations,
        private readonly InvitationMailerInterface $mailer,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Sends nothing if the invitation is gone or another email was asked for since.
     */
    public function execute(string $invitationId, string $mailingId): void
    {
        $email = '';
        $organization = '';
        $expiresAt = new \DateTimeImmutable();
        // Saved before sending, so the link works when it arrives. A retry makes another one.
        $token = $this->change($invitationId, $mailingId, function (OrganizationInvitation $invitation) use (&$email, &$organization, &$expiresAt): string {
            $token = $invitation->issueToken();
            $email = $invitation->getEmail();
            $expiresAt = $invitation->getExpiresAt();
            $organization = (string) $this->entityManager->getRepository(Organization::class)
                ->find($invitation->getOrganizationId())?->getName();

            return $token;
        });
        if ($token === null) {
            return;
        }
        $this->mailer->sendInvitation($email, $organization, $token, $expiresAt);
        $this->change($invitationId, $mailingId, static fn (OrganizationInvitation $invitation) => $invitation->markSent());
    }

    /**
     * @template T
     * @param callable(OrganizationInvitation): T $work
     * @return T|null
     */
    private function change(string $invitationId, string $mailingId, callable $work): mixed
    {
        return $this->entityManager->getConnection()->transactional(function () use ($invitationId, $mailingId, $work): mixed {
            $invitation = $this->invitations->findForUpdate($invitationId);
            if ($invitation === null || $invitation->getMailingId() !== $mailingId) {
                return null;
            }
            $result = $work($invitation);
            $this->invitations->save($invitation);

            return $result;
        });
    }
}
