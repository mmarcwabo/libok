<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;

/**
 * Memberships are not covered by TenantFilter, so every query names its organization.
 */
final class DoctrineOrganizationMembershipRepository implements OrganizationMembershipRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CrossOrganizationAccess $crossOrganization,
    ) {
    }

    public function findInOrganization(string $organizationId, string $userId): ?OrganizationMembership
    {
        $membership = $this->ofUser($organizationId, $userId)->getOneOrNullResult();

        return $membership instanceof OrganizationMembership ? $membership : null;
    }

    public function findInOrganizationForUpdate(string $organizationId, string $userId): ?OrganizationMembership
    {
        $membership = $this->findEvenRemovedForUpdate($organizationId, $userId);

        return $membership?->getStatus() === MembershipStatus::REMOVED ? null : $membership;
    }

    public function findEvenRemovedForUpdate(string $organizationId, string $userId): ?OrganizationMembership
    {
        // No join: it would lock the account too, and two requests could then block each other.
        $membership = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(OrganizationMembership::class, 'm')
            ->where('IDENTITY(m.organization) = :organization')
            ->andWhere('IDENTITY(m.user) = :user')
            ->setParameter('organization', $organizationId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $membership instanceof OrganizationMembership ? $membership : null;
    }

    public function findInOrganizationByEmail(string $organizationId, string $email): ?OrganizationMembership
    {
        $membership = $this->inOrganization($organizationId)
            ->select('m', 'u')
            ->andWhere('u.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();

        return $membership instanceof OrganizationMembership ? $membership : null;
    }

    public function findActiveOfUser(string $userId): array
    {
        /** @var list<OrganizationMembership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('m', 'o')
            ->from(OrganizationMembership::class, 'm')
            ->join('m.organization', 'o')
            ->where('IDENTITY(m.user) = :user')
            ->andWhere('m.status = :active')
            ->orderBy('o.name', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->setParameter('user', $userId)
            ->setParameter('active', MembershipStatus::ACTIVE)
            ->getQuery()
            ->getResult();

        return array_values(array_filter($memberships, static fn (OrganizationMembership $m): bool => $m->isActive()));
    }

    public function paginateInOrganization(
        string $organizationId,
        int $page,
        int $perPage,
        string $sortField,
        string $direction,
    ): array {
        $fieldMap = [
            'created_at' => 'u.createdAt',
            'email' => 'u.email',
            'name' => 'u.name',
        ];

        /** @var list<OrganizationMembership> $rows */
        $rows = $this->inOrganization($organizationId)
            ->select('m', 'u')
            ->orderBy($fieldMap[$sortField] ?? 'u.createdAt', strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC')
            ->addOrderBy('u.id', 'ASC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function countInOrganization(string $organizationId): int
    {
        return (int) $this->inOrganization($organizationId)
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function belongsToAnotherOrganization(string $userId, string $organizationId): bool
    {
        return $this->crossOrganization->accountIsUsedElsewhere($userId, $organizationId);
    }

    public function save(OrganizationMembership $membership): void
    {
        $this->entityManager->persist($membership);
        $this->entityManager->flush();
    }

    private function ofUser(string $organizationId, string $userId): Query
    {
        return $this->inOrganization($organizationId)
            ->select('m', 'u')
            ->andWhere('u.id = :user')
            ->setParameter('user', $userId)
            ->getQuery();
    }

    private function inOrganization(string $organizationId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(OrganizationMembership::class, 'm')
            ->join('m.user', 'u')
            ->where('IDENTITY(m.organization) = :organization')
            ->andWhere('m.status <> :removed')
            ->setParameter('organization', $organizationId)
            ->setParameter('removed', MembershipStatus::REMOVED);
    }
}
