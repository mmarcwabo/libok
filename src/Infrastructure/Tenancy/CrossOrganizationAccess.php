<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Tenancy;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OutboxEvent;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Infrastructure\Services\AuditLogService;
use Psr\Log\LoggerInterface;

/**
 * Every read across organizations, one method per named case. Each use is logged and
 * written to the audit log, in the same transaction as the work it belongs to. If a request
 * is refused, that transaction is rolled back and the entry is written again on its own.
 */
final class CrossOrganizationAccess
{
    /** @var list<array{CrossOrganizationCase, string, string}>|null Uses in the current request. */
    private ?array $uses = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantContext $context,
        private readonly AuditLogService $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function requestStarted(): void
    {
        $this->uses = [];
    }

    public function requestEnded(bool $saved): void
    {
        $uses = $this->uses ?? [];
        $this->uses = null;
        if ($saved) {
            return;
        }
        // Whatever the refused request changed in memory must not be saved with the entry.
        $this->em->clear();
        if ($uses !== []) {
            $this->em->getConnection()->transactional(function () use ($uses): void {
                foreach ($uses as [$case, $objectType, $objectId]) {
                    $this->audit($case, $objectType, $objectId);
                }
            });
        }
    }

    /**
     * Answers yes or no. Which organizations use the account is not revealed.
     */
    public function accountIsUsedElsewhere(string $userId, string $organizationId): bool
    {
        return $this->em->getConnection()->transactional(function () use ($userId, $organizationId): bool {
            $used = $this->context->during(
                CrossOrganizationCase::ACCOUNT_USAGE,
                fn (): bool => (int) $this->em->createQueryBuilder()
                    ->select('COUNT(m.id)')
                    ->from(OrganizationMembership::class, 'm')
                    ->where('IDENTITY(m.user) = :user')
                    ->andWhere('IDENTITY(m.organization) <> :organization')
                    ->andWhere('m.status <> :removed')
                    ->setParameter('user', $userId)
                    ->setParameter('organization', $organizationId)
                    ->setParameter('removed', MembershipStatus::REMOVED)
                    ->getQuery()
                    ->getSingleScalarResult() > 0,
                $userId,
            );
            $this->record(CrossOrganizationCase::ACCOUNT_USAGE, 'users', $userId);

            return $used;
        });
    }

    /**
     * Marks the oldest pending event as processing. The caller then works on it inside
     * its own organization.
     *
     * @return array{id: string, organization_id: string|null}|null
     */
    public function claimOutboxEvent(): ?array
    {
        $claimed = $this->em->getConnection()->transactional(function (): ?array {
            $event = $this->context->during(CrossOrganizationCase::OUTBOX_DISPATCH, function (): ?OutboxEvent {
                $event = $this->em->createQueryBuilder()
                    ->select('e')
                    ->from(OutboxEvent::class, 'e')
                    ->where('e.status = :status')
                    ->andWhere('e.availableAt <= :now')
                    ->orderBy('e.createdAt', 'ASC')
                    ->setMaxResults(1)
                    ->setParameter('status', OutboxEvent::STATUS_PENDING)
                    ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
                    ->getQuery()
                    ->getOneOrNullResult();
                if (!$event instanceof OutboxEvent) {
                    return null;
                }
                $event->markProcessing();
                $this->em->flush();

                return $event;
            });
            if ($event === null) {
                return null;
            }

            $organizationId = $event->getOrganizationId();
            if ($organizationId !== null) {
                $this->context->resolveForJob($organizationId);
            }
            $this->record(CrossOrganizationCase::OUTBOX_DISPATCH, 'outbox_events', $event->getId());

            return ['id' => $event->getId(), 'organization_id' => $organizationId];
        });
        $this->context->reset();

        return $claimed;
    }

    private function record(CrossOrganizationCase $case, string $objectType, string $objectId): void
    {
        $this->logger->info('Cross-organization access', [
            'case' => $case->value,
            'object_type' => $objectType,
            'object_id' => $objectId,
        ]);
        if ($this->uses !== null) {
            $this->uses[] = [$case, $objectType, $objectId];
        }
        $this->audit($case, $objectType, $objectId);
    }

    private function audit(CrossOrganizationCase $case, string $objectType, string $objectId): void
    {
        $this->audit->log(
            userId: $this->context->getUserId(),
            action: 'cross_organization.' . $case->value,
            objectType: $objectType,
            objectId: $objectId,
            ipAddress: 'internal',
        );
    }
}
