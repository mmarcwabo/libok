<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;

/**
 * One sign-in, on one device. It stays the same while its tokens are renewed. The row is
 * deleted when it ends, and every access token names it, so ending it works at once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_sessions')]
#[ORM\Index(name: 'idx_user_sessions_user', columns: ['user_id'])]
class UserSession
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'ip_address', type: 'string', length: 45, nullable: true)]
    private ?string $ipAddress;

    #[ORM\Column(name: 'user_agent', type: 'string', length: 255, nullable: true)]
    private ?string $userAgent;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_used_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $lastUsedAt;

    #[ORM\Column(name: 'expires_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $expiresAt;

    /** When a code of the authenticator app was given for this session. */
    #[ORM\Column(name: 'two_factor_at', type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $twoFactorAt = null;

    public function __construct(User $user, \DateTimeImmutable $expiresAt, ?string $ipAddress = null, ?string $userAgent = null)
    {
        $this->id = Uuid::uuid4()->toString();
        $this->user = $user;
        $this->ipAddress = $ipAddress === null ? null : substr($ipAddress, 0, 45);
        $this->userAgent = $userAgent === null || $userAgent === '' ? null : mb_substr(mb_scrub($userAgent, 'UTF-8'), 0, 255, 'UTF-8');
        $this->createdAt = new \DateTimeImmutable();
        $this->renew($expiresAt);
    }

    public function renew(\DateTimeImmutable $expiresAt): void
    {
        $this->lastUsedAt = new \DateTimeImmutable();
        $this->expiresAt = $expiresAt;
    }

    public function setTwoFactor(bool $given): void
    {
        $this->twoFactorAt = $given ? new \DateTimeImmutable() : null;
    }

    public function hasTwoFactor(): bool
    {
        return $this->twoFactorAt !== null;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): \DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
