<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Domain\Enums\AccountTokenPurpose;
use Ramsey\Uuid\Uuid;

/**
 * A link sent by email to the owner of an account. One per purpose: a new one replaces the
 * one before. The row is deleted when it is used.
 */
#[ORM\Entity]
#[ORM\Table(name: 'account_tokens')]
#[ORM\UniqueConstraint(name: 'uniq_account_tokens_purpose', columns: ['user_id', 'purpose'])]
#[ORM\UniqueConstraint(name: 'uniq_account_tokens_token', columns: ['token_hash'])]
class AccountToken
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'string', length: 20, enumType: AccountTokenPurpose::class)]
    private AccountTokenPurpose $purpose;

    /** Where the link goes: for a change of email, the new address. */
    #[ORM\Column(type: 'string', length: 255)]
    private string $email;

    /** Null until the email leaves. The token itself is never stored. */
    #[ORM\Column(name: 'token_hash', type: 'string', length: 64, nullable: true)]
    private ?string $tokenHash = null;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $expiresAt;

    public function __construct(User $user, AccountTokenPurpose $purpose, string $email)
    {
        $this->id = Uuid::uuid4()->toString();
        $this->user = $user;
        $this->purpose = $purpose;
        $this->email = $email;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = new \DateTimeImmutable($purpose->validFor());
    }

    /**
     * @return string the secret for the link. It can only be read here.
     */
    public function issue(): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->tokenHash = self::hash($token);
        $this->expiresAt = new \DateTimeImmutable($this->purpose->validFor());

        return $token;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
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

    public function getPurpose(): AccountTokenPurpose
    {
        return $this->purpose;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getTokenHash(): ?string
    {
        return $this->tokenHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
