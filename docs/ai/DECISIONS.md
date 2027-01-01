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
