<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\AuditLogService;

/**
 * For someone who lost both the phone and the recovery codes. Only the command line has it:
 * an administrator of one organization must not open an account that others use too.
 */
final class ResetTwoFactorUseCase
{
    public function __construct(
        private readonly TwoFactorRepositoryInterface $repository,
        private readonly TwoFactorCheck $check,
        private readonly UserRepositoryInterface $users,
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly OutboxWriterInterface $outbox,
        private readonly AuditLogService $audit,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return bool false if there is no such account, or if it has nothing to reset
     */
    public function execute(string $email): bool
    {
        return $this->entityManager->getConnection()->transactional(function () use ($email): bool {
            $userId = $this->users->findByEmail(strtolower(trim($email)))?->getId();
            $user = $userId === null ? null : $this->users->findForUpdate($userId);
            if ($user === null || $this->repository->find($user->getId()) === null) {
                return false;
            }
            $this->repository->delete($user->getId());
            $this->sessions->endAll($user->getId());
            $this->check->clear($user->getId());
            $this->outbox->append(SetUpTwoFactorUseCase::CHANGED, ['user_id' => $user->getId(), 'state' => 'off'], $user->getId());
            $this->audit->log(
                userId: null,
                action: 'security.two_factor_reset',
                objectType: 'users',
                objectId: $user->getId(),
                payload: ['by' => 'command line'],
                ipAddress: 'internal',
            );

            return true;
        });
    }
}
