<?php

declare(strict_types=1);

namespace Libok\Domain\Enums;

enum MembershipRole: string
{
    case OWNER = 'owner';
    case ADMIN = 'admin';
    case MANAGER = 'manager';
    case MEMBER = 'member';

    public function rank(): int
    {
        return match ($this) {
            self::OWNER => 40,
            self::ADMIN => 30,
            self::MANAGER => 20,
            self::MEMBER => 10,
        };
    }

    /**
     * Strictly higher: equal ranks never outrank each other.
     */
    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    public function canManageUsers(): bool
    {
        return $this->outranks(self::MEMBER);
    }
}
