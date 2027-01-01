<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Infrastructure\Tenancy\CrossOrganizationCase;
use Libok\Infrastructure\Tenancy\TenantContext;

final class DoctrineOutboxWriter implements OutboxWriterInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantContext $context,
    ) {
    }

    public function append(
        string $type,
        array $payload,
        ?string $aggregateId = null,
        ?string $organizationId = null,
    ): string {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,100}$/', $type) !== 1) {
            throw new \InvalidArgumentException('Invalid outbox event type.');
        }

        $organizationId ??= $this->context->getOrganizationId();
        $event = new OutboxEvent($type, $payload, $aggregateId, $organizationId);
        $organizationId = $event->getOrganizationId();
        $save = function () use ($event): void {
            $this->entityManager->persist($event);
            $this->entityManager->flush();
        };
        if ($organizationId === null) {
            $this->context->during(CrossOrganizationCase::ACCOUNT_EVENT, $save);
        } else {
            $save();
        }

        return $event->getId();
    }
}
