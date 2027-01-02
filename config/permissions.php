<?php

declare(strict_types=1);

use Libok\Domain\Enums\MembershipRole;

/*
 * Every permission, as module.action, with the lowest built-in role that has it.
 * Higher built-in roles have it too. Custom roles list theirs one by one.
 *
 * Adding one here gives it at once to the built-in roles of every organization. Renaming or
 * removing one takes it away from custom roles that list it.
 */
return [
    'files.upload' => MembershipRole::MEMBER,

    'items.read' => MembershipRole::MEMBER,
    'items.create' => MembershipRole::MEMBER,
    'items.update' => MembershipRole::MEMBER,
    'items.delete' => MembershipRole::MEMBER,

    'users.read' => MembershipRole::MANAGER,
    'users.create' => MembershipRole::MANAGER,
    'users.invite' => MembershipRole::MANAGER,
    'users.update' => MembershipRole::MANAGER,
    'users.remove' => MembershipRole::MANAGER,

    'roles.read' => MembershipRole::MANAGER,
    'roles.assign' => MembershipRole::MANAGER,
    'roles.manage' => MembershipRole::ADMIN,

    'organization.security' => MembershipRole::OWNER,
];
