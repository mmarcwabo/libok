<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Libok\Domain\Entities\RefreshToken;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Repositories\RefreshTokenRepositoryInterface;

class DoctrineRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function findByTokenHash(string $tokenHash): ?RefreshToken
    {
        return $this->em->createQueryBuilder()
            ->select('rt')
            ->from(RefreshToken::class, 'rt')
            ->where('rt.tokenHash = :tokenHash')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function save(RefreshToken $token): void
    {
        $this->em->persist($token);
        $this->em->flush();
    }

    public function revokeAllForUser(string $userId): void
    {
        $this->em->createQueryBuilder()
            ->delete(UserSession::class, 's')
            ->where('IDENTITY(s.user) = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    public function deleteExpiredOf(string $sessionId): void
    {
        $this->em->createQueryBuilder()
            ->delete(RefreshToken::class, 'rt')
            ->where('IDENTITY(rt.session) = :session')
            ->andWhere('rt.expiresAt < :now')
            ->setParameter('session', $sessionId)
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    public function deleteExpired(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->delete(RefreshToken::class, 'rt')
            ->where('rt.expiresAt < :now')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }
}
