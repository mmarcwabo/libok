<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Tenancy;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;

/**
 * Who is acting, and in which organization. TenantConnection copies it to the database
 * session at the start of every transaction and whenever it changes inside one.
 */
final class TenantContext
{
    private ?string $organizationId = null;
    private ?Organization $organization = null;
    private ?OrganizationMembership $membership = null;
    private ?string $userId = null;
    private ?CrossOrganizationCase $case = null;
    private string $caseSubject = '';
    private bool $crossTenant = false;

    /** @var (\Closure(): void)|null */
    private ?\Closure $listener = null;

    /**
     * @param \Closure(): void $listener
     */
    public function onChange(\Closure $listener): void
    {
        $this->listener = $listener;
    }

    public function reset(): void
    {
        $this->organizationId = null;
        $this->organization = null;
        $this->membership = null;
        $this->userId = null;
        $this->case = null;
        $this->caseSubject = '';
        $this->crossTenant = false;
        $this->changed();
    }

    /**
     * The authenticated person. Alone, it only lets the database show their own memberships.
     */
    public function identify(string $userId): void
    {
        $this->userId = $userId;
        $this->changed();
    }

    public function resolve(Organization $organization, OrganizationMembership $membership): void
    {
        $this->assertNotReplaced($organization->getId());
        if (!$membership->isActive() || $membership->getOrganization()->getId() !== $organization->getId()) {
            throw new \DomainException('An active membership is required for this organization.');
        }
        $this->organizationId = $organization->getId();
        $this->organization = $organization;
        $this->membership = $membership;
        $this->changed();
    }

    /**
     * A platform administrator may act in an organization without being a member of it.
     */
    public function resolveForPlatformAdministrator(Organization $organization): void
    {
        $this->assertNotReplaced($organization->getId());
        if (!$organization->isActive()) {
            throw new \DomainException('The organization is not active.');
        }
        $this->organizationId = $organization->getId();
        $this->organization = $organization;
        $this->membership = null;
        $this->changed();
    }

    /**
     * Background work has no user: it acts in the organization recorded with the job.
     */
    public function resolveForJob(string $organizationId): void
    {
        if ($organizationId === '') {
            throw new \InvalidArgumentException('An organization id is required.');
        }
        $this->assertNotReplaced($organizationId);
        $this->organizationId = $organizationId;
        $this->changed();
    }

    /**
     * Runs $work with the extra rows of one named case visible, and always leaves it.
     * Business code calls CrossOrganizationAccess, which also writes the audit entry.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function during(CrossOrganizationCase $case, callable $work, string $subject = ''): mixed
    {
        if ($this->case !== null) {
            throw new \LogicException('Cross-organization cases cannot be nested.');
        }
        $this->case = $case;
        $this->caseSubject = $subject;
        try {
            $this->changed();
            $result = $work();
        } catch (\Throwable $error) {
            $this->case = null;
            $this->caseSubject = '';
            try {
                $this->changed();
            } catch (\Throwable) {
                // After a database error PostgreSQL refuses every statement until the
                // rollback, and the rollback itself drops the setting.
            }
            throw $error;
        }
        $this->case = null;
        $this->caseSubject = '';
        $this->changed();

        return $result;
    }

    public function requireOrganizationId(): string
    {
        return $this->organizationId ?? throw new \DomainException('Tenant context is required.');
    }

    public function getOrganizationId(): ?string
    {
        return $this->organizationId;
    }

    public function getOrganization(): ?Organization
    {
        return $this->organization;
    }

    public function getMembership(): ?OrganizationMembership
    {
        return $this->membership;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function isResolved(): bool
    {
        return $this->organizationId !== null;
    }

    /**
     * The values the row-level security policies read. Empty means "not set".
     *
     * @return array<string, string>
     */
    public function databaseSettings(): array
    {
        return [
            'app.organization_id' => $this->organizationId ?? '',
            'app.user_id' => $this->userId ?? '',
            'app.cross_organization_case' => $this->case !== null ? $this->case->value : '',
            'app.cross_organization_subject' => $this->caseSubject,
        ];
    }

    public function isCrossTenant(): bool
    {
        return $this->crossTenant;
    }

    /**
     * Relaxes the PHP check on insert only. The database policies still refuse the row.
     */
    public function enableAuditedCrossTenantAccess(): void
    {
        if ($this->organizationId === null) {
            throw new \LogicException('Resolve an actor tenant before enabling cross-tenant access.');
        }
        $this->crossTenant = true;
    }

    private function assertNotReplaced(string $organizationId): void
    {
        if ($this->organizationId !== null && $this->organizationId !== $organizationId) {
            throw new \LogicException('Tenant context cannot be replaced during a request.');
        }
    }

    private function changed(): void
    {
        if ($this->listener !== null) {
            ($this->listener)();
        }
    }
}
