<?php

declare(strict_types=1);

namespace Libok\Domain;

/**
 * Declares a reference to another tenant-owned entity. The foreign key covers the
 * organization and the id together, so a row cannot point to another organization's row.
 *
 * Doctrine associations cannot express it: map the id as a plain column, and create the
 * same foreign key in the migration, as Version20270102120000 does for item_notes.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class TenantReference
{
    /**
     * @param class-string $target
     */
    public function __construct(
        public readonly string $column,
        public readonly string $target,
        public readonly string $onDelete = 'CASCADE',
    ) {
    }
}
