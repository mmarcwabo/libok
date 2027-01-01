<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Tenancy;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Infrastructure\Persistence\ReopeningEntityManager;
use Libok\Infrastructure\Persistence\TenantConnection;

/**
 * Starts and ends work in an organization: PHP filter, tenant context and database.
 */
final class OrganizationScope
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantContext $context,
    ) {
    }

    /**
     * Forgets everything about earlier work, whatever state an error left it in.
     */
    public function clear(): void
    {
        $this->recover();
        $this->context->reset();
        $filters = $this->em->getFilters();
        if ($filters->isEnabled('tenant')) {
            $filters->disable('tenant');
        }
        $this->em->clear();
    }

    /**
     * Makes the database usable again after an error, in the same organization.
     */
    public function recover(): void
    {
        $connection = $this->em->getConnection();
        if ($connection instanceof TenantConnection) {
            $connection->rollBackAll();
        }
        if ($this->em instanceof ReopeningEntityManager) {
            $this->em->reopenIfClosed();
        }
        $organizationId = $this->context->getOrganizationId();
        if ($organizationId !== null) {
            $this->enableFilter($organizationId);
        }
    }

    public function enableFilter(string $organizationId): void
    {
        $filters = $this->em->getFilters();
        $filter = $filters->isEnabled('tenant') ? $filters->getFilter('tenant') : $filters->enable('tenant');
        $filter->setParameter('organization_id', $organizationId);
    }

    /**
     * What is in an open transaction is not saved, so the work must not count as done. It may
     * run again: anything it committed or sent before stays.
     */
    public function assertNoOpenTransaction(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('The work left a transaction open. Its changes are not saved.');
        }
    }

    /**
     * Runs background work in one organization, or in none, and clears it afterwards.
     * Database work must be inside a transaction: see TenantConnection.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(?string $organizationId, callable $work): mixed
    {
        $this->clear();
        try {
            if ($organizationId !== null) {
                $this->context->resolveForJob($organizationId);
                $this->enableFilter($organizationId);
            }

            $result = $work();
            $this->assertNoOpenTransaction();

            return $result;
        } finally {
            $this->clear();
        }
    }
}
