<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\OutboxWriterInterface;
use Libok\Application\UseCases\Account\CurrentPassword;
use Libok\Application\UseCases\Account\OwnPasswordRequiredException;
use Libok\Domain\Entities\TwoFactor;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\TotpService;

/**
 * Turns two-factor sign-in on and off for one's own account.
 */
final class SetUpTwoFactorUseCase
{
    /** To tell the person by email. */
    public const CHANGED = 'account.two_factor_changed';

    public function __construct(
        private readonly CurrentPassword $currentPassword,
        private readonly TwoFactorRepositoryInterface $repository,
        private readonly TwoFactorCheck $check,
        private readonly UserRepositoryInterface $users,
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly SecretCipher $cipher,
        private readonly TotpService $totp,
        private readonly OutboxWriterInterface $outbox,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Asks for nothing yet. Started again, it replaces the secret that was not confirmed.
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function start(string $userId, #[\SensitiveParameter] string $password): array
    {
        if (!$this->cipher->isConfigured()) {
            throw new TwoFactorUnavailableException();
        }

        return $this->entityManager->getConnection()->transactional(function () use ($userId, $password): array {
            $user = $this->currentPassword->check($userId, $password);
            // Otherwise whoever chose the password could put their own phone on the account,
            // and its owner could not get it back with a password link.
            if (!$user->isPasswordSetByOwner()) {
                throw new OwnPasswordRequiredException();
            }
            if ($this->repository->find($userId)?->isActive() === true) {
                throw new \DomainException('Two-factor sign-in is already on.');
            }
            $secret = $this->totp->generateSecret();
            $this->repository->delete($userId);
            $this->repository->save(new TwoFactor($user, $this->cipher->encrypt($secret, TwoFactor::contextOf($userId))));

            return [
                'secret' => $secret,
                'otpauth_uri' => $this->totp->uri($secret, $user->getEmail(), (string) ($_ENV['APP_NAME'] ?? 'Libok')),
            ];
        });
    }

    /**
     * Keeps the session it is asked from, and ends the others: they began without a code.
     *
     * @return list<string> the recovery codes
     */
    public function confirm(string $userId, string $sessionId, #[\SensitiveParameter] string $code): array
    {
        return $this->entityManager->getConnection()->transactional(function () use ($userId, $sessionId, $code): array {
            $this->users->findForUpdate($userId);
            $twoFactor = $this->repository->find($userId);
            if ($twoFactor === null || !$twoFactor->canBeConfirmed()) {
                throw new \DomainException('Nothing waits for a code. Start again.');
            }
            if (!$this->check->isRight($twoFactor, (string) preg_replace('/\s+/', '', $code))) {
                throw new WrongCodeException();
            }
            $twoFactor->confirm();
            $codes = $twoFactor->renewRecoveryCodes();
            $this->repository->save($twoFactor);
            $this->endOtherSessions($userId, $sessionId, true);

            return $codes;
        });
    }

    public function turnOff(
        string $userId,
        string $sessionId,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code,
    ): void {
        $this->entityManager->getConnection()->transactional(function () use ($userId, $sessionId, $password, $code): void {
            $this->verified($userId, $password, $code);
            $this->repository->delete($userId);
            $this->endOtherSessions($userId, $sessionId, false);
        });
    }

    /**
     * @return list<string> the codes before stop working
     */
    public function renewRecoveryCodes(
        string $userId,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code,
    ): array {
        return $this->entityManager->getConnection()->transactional(function () use ($userId, $password, $code): array {
            $twoFactor = $this->verified($userId, $password, $code);
            $codes = $twoFactor->renewRecoveryCodes();
            $this->repository->save($twoFactor);

            return $codes;
        });
    }

    private function verified(string $userId, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): TwoFactor
    {
        $this->currentPassword->check($userId, $password);
        $twoFactor = $this->repository->find($userId);
        if ($twoFactor === null || !$twoFactor->isActive()) {
            throw new \DomainException('Two-factor sign-in is off.');
        }
        $this->check->check($twoFactor, $code);

        return $twoFactor;
    }

    private function endOtherSessions(string $userId, string $sessionId, bool $isOn): void
    {
        $session = $this->sessions->findActive($sessionId, $userId)
            ?? throw new \DomainException('This session has ended.');
        $session->setTwoFactor($isOn);
        $this->sessions->save($session);
        $this->sessions->endAll($userId, $sessionId);
        $this->outbox->append(self::CHANGED, ['user_id' => $userId, 'state' => $isOn ? 'on' : 'off'], $userId);
    }
}
