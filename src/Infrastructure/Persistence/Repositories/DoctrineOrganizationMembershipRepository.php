<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\Repositories\OrganizationMembershipRepositoryInterface;

/**
 * Memberships are not covered by TenantFilter, so every query names its organization.
 */
final class DoctrineOrganizationMembershipRepository implements OrganizationMembershipRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findInOrganization(string $organizationId, string $userId): ?OrganizationMembership
    {
        $membership = $this->inOrganization($organizationId)
            ->select('m', 'u')
            ->andWhere('u.id = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getOneOrNullResult();

        return $membership instanceof OrganizationMembership ? $membership : null;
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
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(OrganizationMembership::class, 'm')
            ->where('IDENTITY(m.user) = :user')
            ->andWhere('IDENTITY(m.organization) <> :organization')
            ->andWhere('m.status <> :removed')
            ->setParameter('user', $userId)
            ->setParameter('organization', $organizationId)
            ->setParameter('removed', MembershipStatus::REMOVED)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function save(OrganizationMembership $membership): void
    {
        $this->entityManager->persist($membership);
        $this->entityManager->flush();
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
