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

---

### 2027-01-01 - Row-level security (LB-03) and organization in the audit log (LB-05)

**Task**
Make PostgreSQL itself refuse rows of another organization, even if PHP forgets a condition.

**Components affected**
Database roles and policies, tenant context, connection and entity manager, request transaction, audit, idempotency, outbox, queue and worker, readiness, tests, CI.

**Behavior changed**
See ADR-003, "Consequences". New sample table `item_notes`, without an API route.

**Database**
`Version20270102120000` and `database/roles.sql`. See "Database roles" in `README.md`.

**Dependencies**
None.

**Tests**
107 tests pass on SQLite. 160 pass on PostgreSQL, 54 of them new and connected with the application role. The main protections were removed one at a time to confirm that a test fails.

**Verifier**
PASS WITH CONDITIONS. It read no row of another organization. It found seven problems, among them long request ids blocking writes, older table rights surviving the upgrade, and no audit entry for a refused check. All were fixed and tested, except the effect of deleting an account, which is documented. A second verifier reviewed those fixes: PASS WITH CONDITIONS, no leak. It found that an upgrade with an old `GRANT ALL` left readiness on 503, and fixes without a test. Both were corrected, as were its low findings, and not reviewed again.

**Architecture**
ADR-003

**Known limitations**
See "Limits" in `docs/KERNEL.md`. MySQL was not tested. PostgreSQL 16 runs in CI only.

**Follow-up**
LB-04 (permissions per organization), with invitations.

---

### 2027-01-01 - Doctrine caches follow the entity mapping (LB-13)

**Task**
After an upgrade in production, metadata cached by the version before left `organization_id` out of audit entries. Row-level security refused them, and every organization write answered 500.

**Components affected**
`config/services.php`, `MappingFingerprint`, tests.

**Behavior changed**
The metadata, SQL and proxy folders are named after the mapping as loaded, the Doctrine version and the code of `TenantFilter`. Nothing to clear when upgrading. Old folders are left in place.

**Database**
None.

**Dependencies**
None.

**Tests**
`MappingCacheTest` deploys the current version over an older one, with the real file cache. It fails if the fixed names are put back. 108 tests pass on SQLite and 161 on PostgreSQL.

**Known limitations**
Cost: about 0.6 ms per request for 9 entities on a Windows development machine, growing with their number.

### 2027-01-01 - Permissions and roles per organization (LB-04)

**Task**
Every route asks for a named permission. Each organization can define its own roles.

**Components affected**
Router and middleware registry, tenant and user administration middleware, users API, new roles and account APIs, membership entity, routes, OpenAPI.

**Behavior changed**
See `docs/KERNEL.md`, "Roles and permissions". Uploads now need an organization and `files.upload`. Other routes keep the access they had.

**Database**
`Version20270103120000`: table `organization_roles`, optional column `organization_memberships.role_id`.

**Dependencies**
None

**Tests**
SQLite and PostgreSQL: access per role, self-promotion, other organizations, simultaneous changes, and a check that every route names a permission.

**Security review**
Separate verifier, see below

**Verifier**
PASS WITH CONDITIONS. No way for a caller to gain access and no leak between organizations was found. Fixed afterwards: rollback that gave some people more access, hidden characters in role names, server errors on invalid UTF-8, a role table that accepted a malformed permission list, a route test that missed a wrong permission, and gaps in the API description.

**Architecture**
ADR-004

**Known limitations**
No invitation flow yet (LB-12). A request already running when its author loses a permission still completes. Simultaneous changes are tested on PostgreSQL only; MySQL is not tested.

**Follow-up**
LB-12 invitations, then step 5 of the oerp gap list.

### 2027-01-01 - Invitations (LB-12)

**Task**
Let a person join an organization, or return to one, by email.

**Components affected**
New invitation API, entity and worker step; outbox claim; audit action names; CORS headers; simultaneous sign-up.

**Behavior changed**
See `docs/KERNEL.md`, "Invitations". New permission `users.invite`, from manager up. Browsers on another origin may send `X-Organization`. Two simultaneous sign-ups with one email answer 409 instead of 500.

**Database**
`Version20270104120000`: table `organization_invitations`.

**Dependencies**
None

**Tests**
SQLite and PostgreSQL: wrong account, used, expired, cancelled and resent links, loss of the sender's rights, other organizations, simultaneous acceptance, and two workers.

**Security review**
Separate verifier, see below

**Verifier**
PASS WITH CONDITIONS. Nobody could join without the link, open another person's account or see another organization. Fixed afterwards: an older link that undid a removal, a deadlock when the sender's account was deleted during an acceptance (any deadlock now answers 503), `MAIL_*` variables of the process that were ignored without a `.env` file, and a sample sender address that was always refused. The fixes were tested, not reviewed again.

**Architecture**
ADR-005

**Known limitations**
Email is not confirmed at registration and there is no password change or reset (proposed for step 5), so an administrator who created an account may know its password: see ADR-005. MySQL and a real mail server are not tested.

**Follow-up**
Step 5 of the oerp gap list.

### 2027-01-01 - Passwords, emails and sessions (LB-06, part of LB-08)

**Task**
Let people replace, change and confirm what opens their account, and end sessions at once.

**Components affected**
Sign-in, refresh and sign-out; new account routes, entities and worker step; invitations; users API; HTML sign-in; rate limits on registration.

**Behavior changed**
See `docs/KERNEL.md`, "Accounts and sessions", and the breaking changes in ADR-006.

**Database**
`Version20270105120000`: tables `user_sessions` and `account_tokens`, two columns on `users`, `refresh_tokens.session_id`.

**Dependencies**
None

**Tests**
SQLite and PostgreSQL: each link used, replaced, expired, crossed with another purpose or account; sessions listed, ended and stolen; passwords chosen by an administrator; HTML sign-in; simultaneous refresh, reset and sign-in.

**Security review**
Separate verifier, see below

**Verifier**
PASS WITH CONDITIONS. Links, sessions, stolen tokens, simultaneous requests and the migration held. Fixed afterwards: someone who knew a password chosen by an administrator could move the account to their own email, a change of email kept "password chosen by its owner", a failing welcome email cancelled confirmation links, a NUL character in a password answered 500, and two inexact sentences. The fixes were tested, not reviewed again.

**Architecture**
ADR-006

**Known limitations**
MySQL and a real mail server are not tested. An outage of the mail server longer than the retries loses the email: it must be asked for again.

**Follow-up**
Step 5b: origin check, sign-in lockout, remaining rate limits.

### 2027-01-02 - Origin check, pause of sign-in and limits (LB-08)

**Task**
Refuse changes sent by other websites, slow down guessed passwords, and count visitors correctly behind a proxy.

**Components affected**
Route groups, sign-in of the API and of the HTML screens, rate limits, `TRUSTED_PROXIES`, HTML session cookie.

**Behavior changed**
See `docs/KERNEL.md`, "Protection of sign-in and requests", and the consequences in ADR-007.

**Database**
None

**Dependencies**
None

**Tests**
SQLite and PostgreSQL: 14 stated origins, every changing route, many addresses against one account, unknown emails, reset during a pause, HTML sign-in, forged proxy headers, limits on emails and uploads.

**Security review**
Separate verifier, see below

**Verifier**
PASS WITH CONDITIONS. Fixed, each with a test: `//x/login` had a limit of its own, an OPTIONS request ran the handler of an HTML route, the HTML session cookie could lose `Secure` or `SameSite=Strict`, and a simultaneous try could slip past a new pause. The fixes were not reviewed again.

**Architecture**
ADR-007

**Known limitations**
Counters are per web server. Not tested behind a real proxy. Another site can sign someone out of the HTML screens, because `/logout` is a GET.

**Follow-up**
Step 5c: two-factor sign-in.

### 2027-01-02 - Two-factor sign-in (LB-09)

**Task**
A second factor for accounts, which an organization or the platform can require.

**Components affected**
Sign-in of the API and of the HTML screens, sessions, organizations, encryption of secrets, mail, `bin/libok`.

**Behavior changed**
Nothing until someone turns it on. See `docs/KERNEL.md`, "Two-factor sign-in".

**Database**
`Version20270106120000`: `user_two_factor`, `user_sessions.two_factor_at`, `organizations.two_factor_required`.

**Dependencies**
None

**Tests**
SQLite and PostgreSQL: set-up, sign-in, used and wrong codes, recovery codes, missing and replaced key, organizations, platform administrators, HTML screens, command line. Codes are checked against the examples of RFC 6238.

**Security review**
Separate verifier, see below

**Verifier**
PASS WITH CONDITIONS. Fixed, each with a test: a missing key used up the count of wrong codes, a pending sign-in survived a new set-up, a malformed key stopped every sign-in, a pause could last seconds, and a misspelled `PLATFORM_TWO_FACTOR_REQUIRED` was off. Tests were added for simultaneous requests. The fixes were not reviewed again.

**Architecture**
ADR-008

**Known limitations**
It is set up through the API only: the HTML screens have no page for it. Counters are per web server.

**Follow-up**
Step 5d: support access.
