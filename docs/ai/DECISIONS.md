# Architecture Decision Log

## ADR template

### ADR-XXX - Decision title

**Status:** Proposed / Accepted / Superseded / Rejected

**Context**

...

**Decision**

...

**Alternatives considered**

...

**Consequences**

...

**Migration / rollback impact**

...

**Date**

YYYY-MM-DD

---

## ADR-001 - User administration follows the membership role

**Status:** Accepted (owner, 2027-01-01)

**Context**
`/api/v1/users` checked the platform-wide role only. A `manager` could read and delete users of any organization and create a `super_admin` (LB-01).

**Decision**
Authority comes from the membership role in the current organization, and acting on someone needs a strictly higher rank. `super_admin` is the only platform-wide authority. Removing a user ends the membership. An organization cannot edit the name or email of an account that is also used elsewhere.

**Alternatives considered**
Keep platform roles and filter lists by organization: rank would still be platform-wide. Full permissions per organization (oerp ADR-008): planned, outside this change.

**Consequences**
Breaking: a platform `admin` or `manager` without a membership now gets 403 on `/users`. `OperatorMiddleware` stays available but no kernel route uses it. A removed person cannot be added back until an invitation flow exists.

**Migration / rollback impact**
No data change. Former operators need an owner, admin or manager membership.

**Date**
2027-01-01

## ADR-002 - Dates are mapped with their time zone

**Status:** Accepted (owner, 2027-01-01)

**Context**
Migrations created `TIMESTAMP WITH TIME ZONE` columns on PostgreSQL, but most entities declared dates without one. Doctrine reported a difference (LB-10).

**Decision**
Correct the mapping, not the columns. Three text columns become JSON, as mapped.

**Alternatives considered**
Convert the columns to `WITHOUT TIME ZONE`: it rewrites stored dates and loses the offset.

**Consequences**
Date query parameters must be typed `datetimetz_immutable`.

**Migration / rollback impact**
`Version20270101120000` rewrites `users`, `audit_logs` and `outbox_events` under an exclusive lock: plan a short window on large tables. It fails, and changes nothing, if a stored value is not valid JSON. `down()` is provided.

**Date**
2027-01-01

## ADR-003 - The database isolates organizations

**Status:** Accepted (owner, 2027-01-01)

**Context**
Only PHP separated organizations. One forgotten condition, or one raw query, showed every organization's rows (LB-03). Audit entries did not record an organization (LB-05).

**Decision**
- PostgreSQL row-level security, enabled and forced, on every table with an `organization_id`. The PHP filter stays as the first barrier.
- The application connects with a role that owns nothing. Migrations use another role.
- The organization is a setting local to the transaction, so nothing survives a commit, an error or a reused connection. Each API request is one transaction.
- References between tenant tables include the organization. A trigger refuses to move a row.
- Work across organizations has three named cases, each with its own narrow policy. There is no "see everything" setting.
- Audit entries are saved in the transaction of the change, and the application cannot edit or delete them.

**Alternatives considered**
A setting for the whole connection: simpler, but it leaks to the next request after an error or through a connection pool. A database or schema per organization: stronger, but heavy to migrate and operate. A bypass role for the worker: one mistake there would show everything.

**Consequences**
- Tenant rows are visible only inside a transaction.
- If the audit entry cannot be saved, the request fails. Before, the change was kept without one.
- A request that does not answer 2xx saves nothing. A 4xx answer is no longer stored for its idempotency key, so a retry runs again.
- Idempotency runs after sign-in and organization checks. A replay therefore needs a valid session.
- Code that builds `AuditLogService`, `OutboxPublisher`, `DoctrineOutboxWriter`, `AuthMiddleware`, `TenantResolutionMiddleware`, `TenantResetMiddleware` or `DoctrineOrganizationMembershipRepository` by hand must pass the new arguments. `JobQueueInterface::dispatch()` has a new optional argument, which other implementations must add.
- MySQL and SQLite get the structure, not the barrier.

**Migration / rollback impact**
`Version20270102120000` needs both roles (`database/roles.sql`) and stops, changing nothing, if an item has no valid organization. It locks the tenant tables: plan a short window. `down()` is provided, except on SQLite. It removes the policies and drops `item_notes` and the organization of audit entries.

**Date**
2027-01-01

## ADR-004 - Permissions per organization, on every route

**Status:** Accepted (owner, 2027-01-01)

**Context**
Membership roles were stored, but only `/users` looked at them (LB-04). Organizations differ in who may do what (oerp ADR-008).

**Decision**
- One list of permissions in code, without wildcards. Each route names one, and a test fails otherwise.
- The four built-in roles stay in code, with the access they had. Each organization can add roles of its own.
- Rank and permission stay separate. Rank decides on whom one may act, and a custom role places itself with a fixed level below owner.
- Nobody gives a permission or a rank they do not have. The checks run on locked rows of the person and the role. The caller's own access is read once, at the start of the request: a request already running when the caller loses a right still completes.
- Permissions are read from the database on each request, never from the token.

**Alternatives considered**
Copying the built-in roles into each organization: every new permission would then need a data migration. Wildcards, as in Oklass: they needed a growing list of exceptions. Grants and denials per person, as in Oklass: harder to audit, and custom roles cover the need. A level that can change: every membership would have to follow.

**Consequences**
- Breaking: uploads need an organization and `files.upload`.
- Breaking for code: `TenantResolutionMiddleware`, `UserAdministrationMiddleware`, the membership use cases and `UserAdministrator` take new arguments. `MembershipRole::canManageUsers()` is gone: check `users.read` and the other permissions. Other implementations of `OrganizationMembershipRepositoryInterface` need two more methods.
- One more query per request for people with a custom role.
- Adding a permission gives it to the built-in roles of every organization at once.

**Migration / rollback impact**
`Version20270103120000` adds a table and an optional column. Memberships keep their role. `down()` turns holders of a custom role into `member`, and suspends those who had less than a member, so that nobody gains access. Running `up()` again does not undo this.

**Date**
2027-01-01

## ADR-005 - Invitations

**Status:** Accepted (owner, 2027-01-01)

**Context**
A person with an account could not join an organization or return to one (LB-12), and administrators had to choose passwords for new people.

**Decision**
- The link proves that an email arrived, not who is in front of the screen. It can create an account, but never opens an existing one: that person must be signed in.
- The worker makes the secret when it sends the email. Only its hash is stored, so neither the outbox nor a database copy gives access.
- The right to give the role is checked again on acceptance, for the person who invited.
- One new case of reading across organizations, `invitation`: its policy shows the single row whose hash matches, for reading only.
- An open invitation is a row. Accepting or cancelling deletes it, and the audit log keeps the history.
- Two workers no longer take the same outbox event (`FOR UPDATE SKIP LOCKED`).

**Alternatives considered**
Using `MembershipStatus::INVITED`: a membership needs an account, and creating one before consent would reveal or reserve the email. A signed token without a table: it cannot be cancelled. Keeping an invitation valid after its sender leaves: someone removed could still bring people in.

**Consequences**
- `OrganizationMembershipRepositoryInterface` has two more methods for other implementations.
- Built-in roles from manager up can invite at once. Custom roles need `users.invite`.
- `FRONTEND_URL` and a running worker are required.
- The email of an account is not confirmed at registration, and there is no password reset. If someone registered with another person's email, its owner cannot accept until a platform administrator removes that account.
- Accepted risk until passwords can be changed: whoever created an account with `POST /users` may know its password, and can use it to enter every organization that the person joins later. Before invitations, such an account could not join a second organization.
- Accepting locks in this order: account of who invited, invitation, memberships. Code that locks several of these must keep it.
- Delivery is at least once: if the worker stops between sending and saving, the event stays in `processing` and the invitation must be sent again by hand.

**Migration / rollback impact**
`Version20270104120000` adds one table. `down()` drops it, with the open invitations.

**Date**
2027-01-01
