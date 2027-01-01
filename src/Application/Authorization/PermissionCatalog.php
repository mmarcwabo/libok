<?php

declare(strict_types=1);

namespace Libok\Application\Authorization;

use Libok\Domain\Enums\MembershipRole;

/**
 * The permissions that exist, and which built-in roles have them. See config/permissions.php.
 *
 * There are no wildcards: a role has exactly the permissions it names.
 */
final class PermissionCatalog
{
    /**
     * @param array<string, MembershipRole> $permissions permission => lowest built-in role that has it
     */
    public function __construct(private readonly array $permissions)
    {
        foreach (array_keys($permissions) as $permission) {
            if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $permission) !== 1) {
                throw new \LogicException("Invalid permission name: {$permission}");
            }
        }
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_keys($this->permissions);
    }

    public function has(string $permission): bool
    {
        return isset($this->permissions[$permission]);
    }

    /** @return list<string> */
    public function ofBuiltInRole(MembershipRole $role): array
    {
        return array_keys(array_filter(
            $this->permissions,
            static fn (MembershipRole $lowest): bool => $role->rank() >= $lowest->rank(),
        ));
    }
}
