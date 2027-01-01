<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\OrganizationInvitationRepositoryInterface;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Libok\Infrastructure\Tenancy\TenantContext;

final class DoctrineOrganizationInvitationRepository implements OrganizationInvitationRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantContext $context,
        private readonly OrganizationScope $scope,
        private readonly CrossOrganizationAccess $crossOrganization,
    ) {
    }

    public function findForUpdate(string $id): ?OrganizationInvitation
    {
        return $this->lock($this->ofOrganization()->andWhere('i.id = :id')->setParameter('id', $id));
    }

    public function openByToken(string $token): ?OrganizationInvitation
    {
        $hash = OrganizationInvitation::hash($token);
        $id = $this->crossOrganization->enterOrganizationOfInvitation($hash);
        if ($id === null) {
            return null;
        }
        $this->scope->enableFilter($this->context->requireOrganizationId());
        $this->lockInviterOf($id);
        $invitation = $this->findForUpdate($id);

        // It may have been accepted, cancelled or sent again while this waited for the lock.
        return $invitation?->getTokenHash() === $hash ? $invitation : null;
    }

    public function paginate(int $page, int $perPage): array
    {
        /** @var list<OrganizationInvitation> $invitations */
        $invitations = $this->ofOrganization()
            ->select('i')
            ->orderBy('i.createdAt', 'DESC')
            ->addOrderBy('i.id', 'ASC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return $invitations;
    }

    public function countAll(): int
    {
        return (int) $this->ofOrganization()->select('COUNT(i.id)')->getQuery()->getSingleScalarResult();
    }

    public function save(OrganizationInvitation $invitation): void
    {
        try {
            $this->entityManager->persist($invitation);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $error) {
            throw new \InvalidArgumentException('An invitation for this email already exists.', 0, $error);
        }
    }

    public function delete(OrganizationInvitation $invitation): void
    {
        $this->entityManager->remove($invitation);
        $this->entityManager->flush();
    }

    public function deleteByEmail(string $email): void
    {
        $invitation = $this->lock($this->ofOrganization()
            ->andWhere('i.email = :email')
            ->setParameter('email', strtolower(trim($email))));
        if ($invitation !== null) {
            $this->delete($invitation);
        }
    }

    private function lock(QueryBuilder $query): ?OrganizationInvitation
    {
        $invitation = $query
            ->select('i')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invitation instanceof OrganizationInvitation ? $invitation : null;
    }

    /**
     * Keeps the account of who invited as it is until the transaction ends. First, because
     * deleting an account also locks it before its memberships and invitations.
     */
    private function lockInviterOf(string $id): void
    {
        $inviter = $this->ofOrganization()
            ->select('IDENTITY(i.invitedBy)')
            ->andWhere('i.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);
        $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.id = :id')
            ->setParameter('id', $inviter)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    private function ofOrganization(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(OrganizationInvitation::class, 'i')
            ->where('i.organizationId = :organization')
            ->setParameter('organization', $this->context->requireOrganizationId());
    }
}
