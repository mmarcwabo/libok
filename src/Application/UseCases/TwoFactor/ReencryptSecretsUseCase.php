<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\TwoFactor;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\SecretUnreadableException;

/**
 * After APP_ENCRYPTION_KEY was replaced. Then the previous key can be thrown away.
 */
final class ReencryptSecretsUseCase
{
    public function __construct(
        private readonly TwoFactorRepositoryInterface $repository,
        private readonly UserRepositoryInterface $users,
        private readonly SecretCipher $cipher,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{changed: int, unreadable: int}
     */
    public function execute(): array
    {
        if (!$this->cipher->isConfigured() || $this->cipher->hasMalformedKey()) {
            throw new \RuntimeException('APP_ENCRYPTION_KEY, and APP_ENCRYPTION_KEY_PREVIOUS if set, must be 64 hexadecimal characters each.');
        }
        $connection = $this->entityManager->getConnection();
        $result = ['changed' => 0, 'unreadable' => 0];
        foreach ($connection->transactional(fn (): array => $this->repository->userIds()) as $userId) {
            try {
                $result['changed'] += $connection->transactional(fn (): int => $this->reencrypt($userId));
            } catch (SecretUnreadableException) {
                ++$result['unreadable'];
            }
            $this->entityManager->clear();
        }

        return $result;
    }

    private function reencrypt(string $userId): int
    {
        $this->users->findForUpdate($userId);
        $twoFactor = $this->repository->find($userId);
        if ($twoFactor === null) {
            return 0;
        }
        $context = TwoFactor::contextOf($userId);
        $secret = $this->cipher->decrypt($twoFactor->getSecret(), $context);
        if ($this->cipher->usesCurrentKey($twoFactor->getSecret())) {
            return 0;
        }
        $twoFactor->replaceSecret($this->cipher->encrypt($secret, $context));
        $this->repository->save($twoFactor);

        return 1;
    }
}
