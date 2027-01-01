<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Queue;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\MailerInterface;
use Libok\Application\UseCases\Invitation\InvitationMailing;
use Libok\Application\UseCases\Invitation\SendInvitationUseCase;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\CrossOrganizationCase;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Libok\Infrastructure\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

final class OutboxPublisher
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly OrganizationScope $scope,
        private readonly TenantContext $context,
        private readonly CrossOrganizationAccess $crossOrganization,
        private readonly ?SendInvitationUseCase $invitations = null,
    ) {
    }

    public function publishOne(): bool
    {
        $claimed = $this->scope->run(null, $this->crossOrganization->claimOutboxEvent(...));
        if ($claimed === null) {
            return false;
        }
        $this->scope->run($claimed['organization_id'], fn () => $this->publish($claimed['id']));

        return true;
    }

    private function publish(string $id): void
    {
        $event = $this->withEvent($id, static fn (OutboxEvent $event): OutboxEvent => $event);
        try {
            $this->dispatch($event);
            $this->scope->assertNoOpenTransaction();
            $this->withEvent($id, static fn (OutboxEvent $event) => $event->markPublished());
            $this->logger->info('Outbox event published', [
                'outbox_id' => $id,
                'type' => $event->getType(),
            ]);
        } catch (\Throwable $error) {
            // The error may have closed the entity manager or left a transaction open.
            $this->scope->recover();
            $failed = $this->withEvent($id, static function (OutboxEvent $event) use ($error): OutboxEvent {
                $event->markFailed($error);

                return $event;
            });
            $this->logger->error('Outbox event failed', [
                'outbox_id' => $id,
                'type' => $event->getType(),
                'attempt' => $failed->getAttempts(),
                'exception' => $error,
            ]);
        }
    }

    /**
     * Loads the event in its own organization, applies $work and saves it.
     *
     * @template T
     * @param callable(OutboxEvent): T $work
     * @return T
     */
    private function withEvent(string $id, callable $work): mixed
    {
        $run = function () use ($id, $work): mixed {
            $event = $this->entityManager->getRepository(OutboxEvent::class)->findOneBy(['id' => $id]);
            if (!$event instanceof OutboxEvent) {
                throw new \RuntimeException('The claimed outbox event is not visible in its organization.');
            }
            $result = $work($event);
            $this->entityManager->flush();

            return $result;
        };

        return $this->entityManager->getConnection()->transactional(
            fn (): mixed => $this->context->isResolved()
                ? $run()
                : $this->context->during(CrossOrganizationCase::ACCOUNT_EVENT, $run)
        );
    }

    private function dispatch(OutboxEvent $event): void
    {
        $payload = $event->getPayload();
        if ($event->getType() === 'user.registered') {
            $email = $payload['email'] ?? null;
            $name = $payload['name'] ?? null;
            if (!is_string($email) || !is_string($name) || $email === '' || $name === '') {
                throw new \InvalidArgumentException('Invalid user.registered outbox payload.');
            }
            $this->mailer->sendWelcomeNow($email, $name);

            return;
        }

        if ($event->getType() === InvitationMailing::EVENT && $this->invitations !== null) {
            $invitationId = $payload['invitation_id'] ?? null;
            $mailingId = $payload['mailing_id'] ?? null;
            if (!is_string($invitationId) || !is_string($mailingId)) {
                throw new \InvalidArgumentException('Invalid invitation outbox payload.');
            }
            $this->invitations->execute($invitationId, $mailingId);

            return;
        }

        throw new \RuntimeException('No publisher for outbox type ' . $event->getType());
    }
}
