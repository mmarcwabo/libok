<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Domain\Entities\Concerns\OrganizationOwned;
use Libok\Domain\TenantReference;
use Ramsey\Uuid\Uuid;

/**
 * Sample of a tenant table that refers to another one. It has no API route.
 */
#[ORM\Entity]
#[ORM\Table(name: 'item_notes')]
#[ORM\Index(name: 'idx_item_notes_item', columns: ['organization_id', 'item_id'])]
#[TenantReference(column: 'item_id', target: Item::class)]
class ItemNote
{
    use OrganizationOwned;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'item_id', type: 'string', length: 36)]
    private string $itemId;

    #[ORM\Column(type: 'text')]
    private string $body;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(Item $item, string $body)
    {
        $this->id = Uuid::uuid4()->toString();
        $this->setOrganizationId($item->getOrganizationId());
        $this->itemId = $item->getId();
        $this->body = $body;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getItemId(): string
    {
        return $this->itemId;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
