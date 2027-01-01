<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;

final class DoctrineUserSessionRepository implements UserSessionRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findActive(string $id, string $userId): ?UserSession
    {
        $session = $this->active($userId)
            ->andWhere('s.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $session instanceof UserSession ? $session : null;
    }

    public function findAllActive(string $userId): array
    {
        /** @var list<UserSession> $sessions */
        $sessions = $this->active($userId)
            ->orderBy('s.lastUsedAt', 'DESC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $sessions;
    }

    public function save(UserSession $session): void
    {
        $this->entityManager->persist($session);
        $this->entityManager->flush();
    }

    public function end(string $id, string $userId): bool
    {
        return $this->deleteOf($userId)
            ->andWhere('s.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute() > 0;
    }

    public function endAll(string $userId, ?string $exceptId = null): int
    {
        $query = $this->deleteOf($userId);
        if ($exceptId !== null) {
            $query->andWhere('s.id <> :except')->setParameter('except', $exceptId);
        }

        return (int) $query->getQuery()->execute();
    }

    public function deleteExpired(string $userId): void
    {
        $this->deleteOf($userId)
            ->andWhere('s.expiresAt <= :now')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    private function active(string $userId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(UserSession::class, 's')
            ->where('IDENTITY(s.user) = :user')
            ->andWhere('s.expiresAt > :now')
            ->setParameter('user', $userId)
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE);
    }

    private function deleteOf(string $userId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->delete(UserSession::class, 's')
            ->where('IDENTITY(s.user) = :user')
            ->setParameter('user', $userId);
    }
}
