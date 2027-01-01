<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Repositories\OrganizationRoleRepositoryInterface;
use Libok\Infrastructure\Tenancy\TenantContext;

/**
 * Names the organization in every query, in addition to TenantFilter.
 */
final class DoctrineOrganizationRoleRepository implements OrganizationRoleRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantContext $context,
    ) {
    }

    public function findById(string $id): ?OrganizationRole
    {
        $role = $this->byId($id)->getOneOrNullResult();

        return $role instanceof OrganizationRole ? $role : null;
    }

    public function findForUpdate(string $id): ?OrganizationRole
    {
        $role = $this->byId($id)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $role instanceof OrganizationRole ? $role : null;
    }

    public function findAll(): array
    {
        /** @var list<OrganizationRole> $roles */
        $roles = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(OrganizationRole::class, 'r')
            ->where('r.organizationId = :organization')
            ->orderBy('r.name', 'ASC')
            ->setParameter('organization', $this->context->requireOrganizationId())
            ->getQuery()
            ->getResult();

        return $roles;
    }

    public function isUsed(OrganizationRole $role): bool
    {
        foreach ([
            OrganizationMembership::class => 'IDENTITY(x.organization)',
            OrganizationInvitation::class => 'x.organizationId',
        ] as $holder => $organization) {
            $count = (int) $this->entityManager->createQueryBuilder()
                ->select('COUNT(x.id)')
                ->from($holder, 'x')
                ->where($organization . ' = :organization')
                ->andWhere('x.roleId = :role')
                ->setParameter('organization', $role->getOrganizationId())
                ->setParameter('role', $role->getId())
                ->getQuery()
                ->getSingleScalarResult();
            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    public function save(OrganizationRole $role): void
    {
        try {
            $this->entityManager->persist($role);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $error) {
            throw new \InvalidArgumentException('A role with this name already exists.', 0, $error);
        }
    }

    public function delete(OrganizationRole $role): void
    {
        $this->entityManager->remove($role);
        $this->entityManager->flush();
    }

    private function byId(string $id): Query
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(OrganizationRole::class, 'r')
            ->where('r.id = :id')
            ->andWhere('r.organizationId = :organization')
            ->setParameter('id', $id)
            ->setParameter('organization', $this->context->requireOrganizationId())
            ->getQuery();
    }
}
