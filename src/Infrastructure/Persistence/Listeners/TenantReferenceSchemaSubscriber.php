<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence\Listeners;

use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;
use Libok\Domain\Entities\Concerns\OrganizationOwned;
use Libok\Domain\TenantReference;

/**
 * Adds the foreign keys that the mapping cannot express, so that schema validation
 * checks them too.
 */
final class TenantReferenceSchemaSubscriber implements EventSubscriber
{
    /** @var (\Closure(class-string): string)|null */
    private ?\Closure $tableName = null;

    public function bind(EntityManagerInterface $em): void
    {
        $this->tableName = static fn (string $class): string => $em->getClassMetadata($class)->getTableName();
    }

    public function getSubscribedEvents(): array
    {
        return [ToolEvents::postGenerateSchemaTable];
    }

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args): void
    {
        $class = $args->getClassMetadata()->getReflectionClass();
        $table = $args->getClassTable();
        if (in_array(OrganizationOwned::class, $class->getTraitNames(), true)) {
            $table->addForeignKeyConstraint(
                'organizations',
                ['organization_id'],
                ['id'],
                ['onDelete' => 'RESTRICT'],
                'fk_' . $table->getName() . '_organization',
            );
        }
        foreach ($class->getAttributes(TenantReference::class) as $attribute) {
            $reference = $attribute->newInstance();
            if ($this->tableName === null) {
                throw new \LogicException('The subscriber needs an entity manager.');
            }
            $table->addForeignKeyConstraint(
                ($this->tableName)($reference->target),
                ['organization_id', $reference->column],
                ['organization_id', 'id'],
                ['onDelete' => $reference->onDelete],
                'fk_' . $table->getName() . '_' . $reference->column,
            );
        }
    }
}
