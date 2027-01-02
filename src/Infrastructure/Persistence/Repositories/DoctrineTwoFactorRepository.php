<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Libok\Domain\Entities\TwoFactor;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;

final class DoctrineTwoFactorRepository implements TwoFactorRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function find(string $userId): ?TwoFactor
    {
        $found = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(TwoFactor::class, 't')
            ->where('IDENTITY(t.user) = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $found instanceof TwoFactor ? $found : null;
    }

    public function save(TwoFactor $twoFactor): void
    {
        $this->entityManager->persist($twoFactor);
        $this->entityManager->flush();
    }

    public function delete(string $userId): void
    {
        $found = $this->find($userId);
        if ($found !== null) {
            $this->entityManager->remove($found);
            $this->entityManager->flush();
        }
    }

    public function userIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(t.user)')
            ->from(TwoFactor::class, 't')
            ->getQuery()
            ->getSingleColumnResult();

        return $ids;
    }
}
