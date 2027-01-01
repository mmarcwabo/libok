<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

/**
 * What the caller may do in the current organization, read again on every request.
 */
final class Access
{
    /**
     * @param list<string> $permissions
     */
    private function __construct(
        private readonly bool $platform,
        private readonly array $permissions,
    ) {
    }

    /**
     * @param list<string> $permissions
     */
    public static function to(array $permissions): self
    {
        return new self(false, $permissions);
    }

    /** A platform administrator has every permission. */
    public static function platform(PermissionCatalog $catalog): self
    {
        return new self(true, $catalog->all());
    }

    public function isPlatform(): bool
    {
        return $this->platform;
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /**
     * @param list<string> $permissions
     */
    public function allowsAll(array $permissions): bool
    {
        return array_diff($permissions, $this->permissions) === [];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return $this->permissions;
    }
}
