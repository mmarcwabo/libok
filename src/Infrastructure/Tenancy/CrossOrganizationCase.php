<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Tenancy;

/**
 * The only reasons to touch rows outside the current organization.
 *
 * Each case has its own narrow policy in the database: none of them opens every row.
 * Adding one needs a migration and a decision in docs/ai/DECISIONS.md.
 */
enum CrossOrganizationCase: string
{
    /** The worker takes the next pending outbox event, whichever organization it belongs to. */
    case OUTBOX_DISPATCH = 'outbox_dispatch';

    /** Is this one account also used by another organization? */
    case ACCOUNT_USAGE = 'account_usage';

    /** The person invited knows the token of one invitation, not its organization. */
    case INVITATION = 'invitation';

    /** Rows that belong to no organization, such as the audit entry of a sign-in. */
    case ACCOUNT_EVENT = 'account_event';
}
