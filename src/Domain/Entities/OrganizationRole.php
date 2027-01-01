<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Domain\Entities\Concerns\OrganizationOwned;
use Libok\Domain\Enums\MembershipRole;
use Ramsey\Uuid\Uuid;

/**
 * A role an organization defines for itself. The built-in ones are not stored.
 *
 * The level places it among the built-in ranks, which decides who can manage whom. It gives
 * no permission, and cannot change: memberships copy it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organization_roles')]
#[ORM\UniqueConstraint(name: 'uniq_organization_roles_name', columns: ['organization_id', 'name'])]
#[ORM\UniqueConstraint(name: 'uniq_organization_roles_id', columns: ['organization_id', 'id'])]
class OrganizationRole
{
    use OrganizationOwned;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 80)]
    private string $name;

    #[ORM\Column(type: 'string', length: 20, enumType: MembershipRole::class)]
    private MembershipRole $level;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $permissions;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string> $permissions
     */
    public function __construct(string $organizationId, string $name, MembershipRole $level, array $permissions)
    {
        if ($level === MembershipRole::OWNER) {
            throw new \InvalidArgumentException('A custom role must be below owner.');
        }
        $this->id = Uuid::uuid4()->toString();
        $this->setOrganizationId($organizationId);
        $this->level = $level;
        $this->createdAt = new \DateTimeImmutable();
        $this->change($name, $permissions);
    }

    /**
     * @param list<string> $permissions
     */
    public function change(string $name, array $permissions): void
    {
        // Invisible characters must not hide the name of a built-in role.
        $name = preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $name) ?? '';
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/\p{Cc}/u', $name) === 1) {
            throw new \InvalidArgumentException('A role name of 1 to 80 characters is required.');
        }
        if (MembershipRole::tryFrom(mb_strtolower(preg_replace('/\p{Cf}/u', '', $name) ?? '')) !== null) {
            throw new \InvalidArgumentException('This name belongs to a built-in role.');
        }
        $permissions = array_values(array_unique($permissions));
        sort($permissions);
        $this->name = $name;
        $this->permissions = $permissions;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLevel(): MembershipRole
    {
        return $this->level;
    }

    /** @return list<string> */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
