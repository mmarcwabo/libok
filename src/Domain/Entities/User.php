<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Application\DTOs\UserData;
use Ramsey\Uuid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_email', columns: ['email'])]
#[ORM\Index(name: 'idx_users_status', columns: ['status'])]
#[ORM\Index(name: 'idx_users_created_at', columns: ['created_at'])]
class User
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_ARCHIVED];

    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MANAGER = 'manager';
    public const ROLE_MEMBER = 'member';

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 255)]
    private string $name;

    #[ORM\Column(type: 'string', length: 255)]
    private string $email;

    #[ORM\Column(type: 'string', length: 255)]
    private string $password;

    #[ORM\Column(type: 'string', length: 20, options: ['default' => self::STATUS_ACTIVE])]
    private string $status = self::STATUS_ACTIVE;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $roles = [self::ROLE_MEMBER];

    /** A new sign-up: no sign-in until the link sent to the address is used. */
    #[ORM\Column(name: 'email_confirmation_pending', type: 'boolean', options: ['default' => false])]
    private bool $emailConfirmationPending = false;

    /**
     * False if an administrator chose the password, or if nobody knows who did. Whoever
     * chose it can sign in as this person.
     */
    #[ORM\Column(name: 'password_set_by_owner', type: 'boolean', options: ['default' => false])]
    private bool $passwordSetByOwner = false;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string> $roles
     */
    public function __construct(string $name, string $email, string $password, array $roles = [self::ROLE_MEMBER])
    {
        $this->id = Uuid::uuid4()->toString();
        $this->name = $name;
        $this->email = $email;
        $this->password = $password;
        $this->roles = $roles === [] ? [self::ROLE_MEMBER] : array_values($roles);
        $this->status = self::STATUS_ACTIVE;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): void
    {
        $this->password = $password;
    }

    public function isEmailConfirmationPending(): bool
    {
        return $this->emailConfirmationPending;
    }

    public function requireEmailConfirmation(): void
    {
        $this->emailConfirmationPending = true;
    }

    public function confirmEmail(): void
    {
        $this->emailConfirmationPending = false;
    }

    public function isPasswordSetByOwner(): bool
    {
        return $this->passwordSetByOwner;
    }

    public function markPasswordSetByOwner(): void
    {
        $this->passwordSetByOwner = true;
    }

    public function forgetWhoSetPassword(): void
    {
        $this->passwordSetByOwner = false;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid user status.');
        }
        $this->status = $status;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * @return list<string>
     */
    public function getRoleNames(): array
    {
        return array_values($this->roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): void
    {
        $this->roles = $roles === [] ? [self::ROLE_MEMBER] : array_values($roles);
    }

    public function hasRole(string $roleName): bool
    {
        return in_array($roleName, $this->getRoleNames(), true);
    }

    public function isPlatformAdministrator(): bool
    {
        return $this->hasRole(self::ROLE_SUPER_ADMIN);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function toDto(): UserData
    {
        return new UserData(
            $this->id,
            $this->name,
            $this->email,
            $this->createdAt->format('Y-m-d H:i:s')
        );
    }
}
