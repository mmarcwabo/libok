<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Account;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\AccountTokenRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;

/**
 * For a new sign-up. Nobody is signed in by it.
 */
final class ConfirmEmailUseCase
{
    public const CONFIRMED = 'account.email_confirmed';

    public function __construct(
        private readonly AccountTokenRepositoryInterface $tokens,
        private readonly UserRepositoryInterface $users,
        private readonly OutboxWriterInterface $outbox,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return User|null null if the link cannot be used
     */
    public function execute(#[\SensitiveParameter] string $token): ?User
    {
        return $this->entityManager->getConnection()->transactional(function () use ($token): ?User {
            $open = $this->tokens->open($token, AccountTokenPurpose::EMAIL_CONFIRMATION);
            if ($open === null) {
                return null;
            }
            $user = $open->getUser();
            $user->confirmEmail();
            $this->users->save($user);
            $this->tokens->deleteAll($user->getId(), AccountTokenPurpose::EMAIL_CONFIRMATION);
            $this->outbox->append(self::CONFIRMED, ['email' => $user->getEmail(), 'name' => $user->getName()], $user->getId());

            return $user;
        });
    }
}
