<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Enums\MembershipStatus;
use Libok\Domain\TenantReference;
use Ramsey\Uuid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'organization_memberships')]
#[ORM\UniqueConstraint(name: 'uniq_organization_membership', columns: ['organization_id', 'user_id'])]
#[ORM\Index(name: 'idx_membership_user_active', columns: ['user_id', 'status', 'is_default'])]
#[ORM\Index(name: 'idx_membership_role', columns: ['organization_id', 'role_id'])]
#[TenantReference(column: 'role_id', target: OrganizationRole::class, onDelete: 'RESTRICT')]
class OrganizationMembership
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Organization::class)]
    #[ORM\JoinColumn(name: 'organization_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Organization $organization;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'string', length: 20, enumType: MembershipStatus::class)]
    private MembershipStatus $status = MembershipStatus::ACTIVE;

    #[ORM\Column(type: 'string', length: 20, enumType: MembershipRole::class)]
    private MembershipRole $role = MembershipRole::MEMBER;

    /** Set for a custom role. $role is then its level, and gives no permission. */
    #[ORM\Column(name: 'role_id', type: 'string', length: 36, nullable: true)]
    private ?string $roleId = null;

    #[ORM\Column(name: 'is_default', type: 'boolean')]
    private bool $default = false;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Organization $organization, User $user, MembershipRole|OrganizationRole $role = MembershipRole::MEMBER)
    {
        $this->id = Uuid::uuid4()->toString();
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->organization = $organization;
        $this->user = $user;
        $this->setRole($role);
        $this->status = MembershipStatus::ACTIVE;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = $id;
    }

    public function getOrganization(): Organization
    {
        return $this->organization;
    }

    public function setOrganization(Organization $organization): void
    {
        $this->organization = $organization;
        $this->touch();
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): void
    {
        $this->user = $user;
        $this->touch();
    }

    public function getStatus(): MembershipStatus
    {
        return $this->status;
    }

    public function setStatus(MembershipStatus $status): void
    {
        $this->status = $status;
        $this->touch();
    }

    /**
     * The rank: a built-in role, or the level of the custom one.
     */
    public function getRole(): MembershipRole
    {
        return $this->role;
    }

    public function getRoleId(): ?string
    {
        return $this->roleId;
    }

    public function setRole(MembershipRole|OrganizationRole $role): void
    {
        $this->role = $role instanceof OrganizationRole ? $role->getLevel() : $role;
        $this->roleId = $role instanceof OrganizationRole ? $role->getId() : null;
        $this->touch();
    }

    public function isDefault(): bool
    {
        return $this->default;
    }

    public function setDefault(bool $default): void
    {
        $this->default = $default;
        $this->touch();
    }

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::ACTIVE && $this->organization->isActive();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
