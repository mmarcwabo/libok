<?php

declare(strict_types=1);

namespace Libok\Application\UseCases\Invitation;

use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationInvitation;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;

/**
 * An invitation that can be accepted now, and the account of the person invited, if any.
 */
final class OpenInvitation
{
    public function __construct(
        public readonly OrganizationInvitation $invitation,
        public readonly Organization $organization,
        public readonly MembershipRole|OrganizationRole $role,
        public readonly ?User $account,
    ) {
    }
}
