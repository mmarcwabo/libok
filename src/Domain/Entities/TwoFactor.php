<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;

/**
 * The authenticator app of one account. Until the first code is confirmed it asks for nothing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_two_factor')]
class TwoFactor
{
    private const RECOVERY_CODES = 8;
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Encrypted: see SecretCipher. */
    #[ORM\Column(type: 'string', length: 255)]
    private string $secret;

    /** @var list<string> Hashes. Each code works once. */
    #[ORM\Column(name: 'recovery_codes', type: 'json')]
    private array $recoveryCodes = [];

    /** The period of the last code used. */
    #[ORM\Column(name: 'last_counter', type: 'integer', nullable: true)]
    private ?int $lastCounter = null;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'confirmed_at', type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    public function __construct(User $user, string $encryptedSecret)
    {
        $this->user = $user;
        $this->secret = $encryptedSecret;
        $this->createdAt = new \DateTimeImmutable();
    }

    /** What the stored secret is tied to. */
    public static function contextOf(string $userId): string
    {
        return 'two-factor:' . $userId;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function replaceSecret(string $encryptedSecret): void
    {
        $this->secret = $encryptedSecret;
    }

    public function isActive(): bool
    {
        return $this->confirmedAt !== null;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    /** A secret shown long ago may have been seen since. */
    public function canBeConfirmed(): bool
    {
        return !$this->isActive() && $this->createdAt > new \DateTimeImmutable('-1 hour');
    }

    public function confirm(): void
    {
        $this->confirmedAt = new \DateTimeImmutable();
    }

    public function getLastCounter(): ?int
    {
        return $this->lastCounter;
    }

    public function useCounter(int $counter): void
    {
        $this->lastCounter = $counter;
    }

    /**
     * @return list<string> shown once: only the hashes are kept
     */
    public function renewRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; ++$i) {
            $code = '';
            for ($n = 0; $n < 16; ++$n) {
                $code .= self::ALPHABET[random_int(0, 31)];
            }
            $codes[] = implode('-', str_split($code, 4));
        }
        $this->recoveryCodes = array_map(self::hash(...), $codes);

        return $codes;
    }

    public function useRecoveryCode(#[\SensitiveParameter] string $code): bool
    {
        $hash = self::hash($code);
        $left = array_values(array_filter($this->recoveryCodes, static fn (string $one): bool => !hash_equals($one, $hash)));
        $used = count($left) < count($this->recoveryCodes);
        $this->recoveryCodes = $left;

        return $used;
    }

    public function countRecoveryCodes(): int
    {
        return count($this->recoveryCodes);
    }

    /** 80 random bits: a slow hash would add nothing. */
    private static function hash(#[\SensitiveParameter] string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }
}
