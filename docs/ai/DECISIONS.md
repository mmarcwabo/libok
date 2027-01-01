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
