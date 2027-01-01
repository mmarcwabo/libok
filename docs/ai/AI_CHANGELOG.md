# AI Change Log

This is not the product changelog. It records significant AI-assisted engineering changes and their verification state.

## Entry template

### YYYY-MM-DD - Task title

**Task**
...

**Components affected**
...

**Behavior changed**
...

**Database**
None / details

**Dependencies**
None / details

**Tests**
...

**Security review**
Not required / Passed / Findings

**Verifier**
PASS / PASS WITH CONDITIONS / FAIL / Not run

**Architecture**
No structural change / ADR reference

**Known limitations**
...

**Follow-up**
...


---

### 2027-01-01 - Tenant safety (LB-01, LB-02, LB-11) and CI on PostgreSQL

**Task**
Make the users API tenant-safe, keep no state between requests, get every test green, and run CI on PHP 8.3 with SQLite and PostgreSQL 16.

**Components affected**
Users API and use cases, tenant middleware and context, item repository, entity date mappings, HTML user screens, test helpers, CI.

**Behavior changed**
See `docs/KERNEL.md`, "Users and ranks". Platform `admin` and `manager` roles no longer open `/users`. HTML user screens need a platform administrator.

**Database**
`Version20270101120000`, PostgreSQL only. See ADR-002.

**Dependencies**
PHPMailer 6.12 to 7.5 and php-jwt 6.4 to 7.3 (approved by the owner), plus in-range updates. `composer audit`: from 33 advisories to none.

**Tests**
106 tests pass on SQLite and on PostgreSQL 15. PostgreSQL 16 runs in CI only.

**Security review**
Part of the verifier review: no bypass or leak found.

**Verifier**
PASS WITH CONDITIONS. The condition (entity manager closed after a failed write, in a long-running process) is documented in `docs/KERNEL.md`.

**Architecture**
ADR-001, ADR-002

**Known limitations**
No way to add back a removed person. No long-running runner. Rank checks take no lock.

**Follow-up**
LB-03 (row-level security), then LB-04 (permissions).
