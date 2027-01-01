<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Repositories;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Libok\Domain\Entities\AccountToken;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;

final class DoctrineAccountTokenRepository implements AccountTokenRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepositoryInterface $users,
    ) {
    }

    public function open(#[\SensitiveParameter] string $token, AccountTokenPurpose $purpose): ?AccountToken
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return null;
        }
        $found = $this->lockBy('tokenHash', AccountToken::hash($token));

        return $found !== null && $found->getPurpose() === $purpose && !$found->isExpired() ? $found : null;
    }

    public function findForUpdate(string $id): ?AccountToken
    {
        return $this->lockBy('id', $id);
    }

    public function replace(AccountToken $token): void
    {
        $this->deleteAll($token->getUser()->getId(), $token->getPurpose());
        $this->save($token);
    }

    public function save(AccountToken $token): void
    {
        $this->entityManager->persist($token);
        $this->entityManager->flush();
    }

    public function deleteAll(string $userId, ?AccountTokenPurpose $purpose = null): void
    {
        $query = $this->entityManager->createQueryBuilder()
            ->delete(AccountToken::class, 't')
            ->where('IDENTITY(t.user) = :user')
            ->setParameter('user', $userId);
        if ($purpose !== null) {
            $query->andWhere('t.purpose = :purpose')->setParameter('purpose', $purpose);
        }
        $query->getQuery()->execute();
    }

    /**
     * @param 'id'|'tokenHash' $field
     */
    private function lockBy(string $field, string $value): ?AccountToken
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(AccountToken::class, 't')
            ->where("t.{$field} = :value")
            ->setParameter('value', $value);
        $owner = (clone $query)
            ->select('IDENTITY(t.user)')
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);
        if (!is_string($owner) || $this->users->findForUpdate($owner)?->isActive() !== true) {
            return null;
        }
        // Read again: it may have been used or replaced while this waited for the account.
        $token = $query
            ->select('t')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $token instanceof AccountToken ? $token : null;
    }
}
