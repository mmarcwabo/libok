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
- Two risks accepted here, an unconfirmed email and a password known by an administrator, are closed by ADR-006.
- Accepting locks in this order: account of who invited, invitation, memberships. Code that locks several of these must keep it.
- Delivery is at least once: if the worker stops between sending and saving, the event stays in `processing` and the invitation must be sent again by hand.

**Migration / rollback impact**
`Version20270104120000` adds one table. `down()` drops it, with the open invitations.

**Date**
2027-01-01

---

## ADR-006 - Passwords, emails and sessions

**Status:** Accepted (owner, 2027-01-01)

**Context**
Nobody could change or replace a password, emails were never confirmed, and an access token stayed good for 15 minutes after signing out (LB-06, part of LB-08). An administrator could know the password of an account that later joined another organization (ADR-005).

**Decision**
- A session is a row, and every access token names it. It is checked on each request and deleted when it ends. This costs one query by primary key per request.
- A refresh token used a second time ends its session, because the owner and the thief look the same. Within 10 seconds it is only refused, because two tabs do that.
- The request is refused and rolled back, so the session is ended in a second transaction (`AFTER_REFUSAL`).
- Links sent by email follow the scheme of invitations. For someone not signed in, the worker looks for the account, so the answer and its timing reveal nothing.
- Two facts are kept on the account: an email still to confirm, for sign-ups only, and a password chosen by its owner. Only an emailed link, an invitation or a sign-up shows the second.
- Only the person changes their email. The link to the new address works for them alone, signed in: otherwise a mistyped address would give the account away. It needs a password chosen by its owner, or whoever knows an administrator's password could move the account to an address of theirs. Afterwards that fact is unknown again, because it was shown for the previous address.
- The account is locked first, then its sessions and links, in every request.

**Alternatives considered**
A list of refused access tokens: it needs the same query and a clean-up. Short access tokens without a check: ending a session would not work at once. Marking old accounts as "password chosen by its owner": it would leave the risk of ADR-005 open. Letting administrators change emails: with "forgotten password" that gives them the account.

**Consequences**
- Breaking: everyone signs in again once. `PATCH /users/{id}` refuses another email. A sign-up cannot sign in before it confirms. Existing accounts set a password by email before they accept an invitation or change their email.
- `FRONTEND_URL`, a mail server and a running worker are required for sign-ups.
- `UserRepositoryInterface` and `RefreshTokenRepositoryInterface` have one more method each, and the constructors of `AuthMiddleware`, `LoginUseCase`, `LogoutUseCase`, `RefreshTokenUseCase` and the HTML controllers changed.
- Someone who lost their mailbox cannot be helped by an administrator through the API.
- Someone can sign up with the address of another person. If that person opens the confirmation link, both can use the account until its owner resets the password. The email warns against it.
- `POST /auth/register` still tells that an email is taken.
- If the answer to a refresh is lost and the client tries again later than 10 seconds, the person must sign in again.

**Migration / rollback impact**
`Version20270105120000` adds two tables and two columns on `users`, and empties `refresh_tokens`. `down()` suspends sign-ups that were never confirmed, because the earlier version would let them in.

**Date**
2027-01-01

---

## ADR-007 - Origin check, pause of sign-in and trusted proxies

**Status:** Accepted (owner, 2027-01-02)

**Context**
Only `SameSite` cookies kept other websites from sending changes. Sign-in was limited by address alone, so one account could be guessed from many addresses, while an office behind one address was blocked after 5 tries (LB-08).

**Decision**
- Compare `Origin` (or `Referer` when it is missing or hidden) with this site and the configured ones. No token in forms: the front end is on another origin, and there is nothing to keep in step.
- Without cookies, another origin is still refused: a site could otherwise sign a visitor in to an account of the attacker.
- Count failures by email, before the password is checked, whether or not an account exists. Both cases do the same work, including the audit entry.
- A pause stops everyone, also with the right password: another answer would confirm a guess.
- The limit per address goes from 5 to 20.
- Believe `X-Forwarded-For` and `X-Forwarded-Proto` only from `TRUSTED_PROXIES`, empty by default.

**Alternatives considered**
Locking the account in the database until an administrator acts: a weapon against colleagues. Counting by email and address together: many addresses would stay unlimited. A captcha: an outside service.

**Consequences**
- Breaking: scripts that use the cookies must send `Origin` for every change.
- Breaking: with `APP_ENV=production` the HTML screens need HTTPS, as the API already did.
- A path such as `//x/login` no longer reaches a route, and OPTIONS no longer runs a handler.
- Anyone who knows an email can delay a new sign-in by 15 minutes, again and again. The person can use the password link, at most 3 times an hour.
- A successful sign-in forgets the failures before it, so someone can guess 9 passwords between two sign-ins of the owner.
- Counters are lost when the cache is cleared, and are separate on each web server.
- `LoginUserUseCase` needs two more arguments.

**Migration / rollback impact**
None.

**Date**
2027-01-02

---

## ADR-008 - Two-factor sign-in

**Status:** Accepted (owner, 2027-01-02)

**Context**
A stolen password opened everything. Customers of oerp want to require more from their staff (LB-09), and an account may belong to several organizations.

**Decision**
- Codes of an authenticator app (RFC 6238), adapted from Oklass, with 8 recovery codes. No new dependency: the front end draws the QR code.
- The session remembers that a code was given. Organizations and the platform check the session, not the account.
- An organization shuts out only itself. It cannot see or reset the second factor of an account.
- Secrets are encrypted with AES-256-GCM, tied to their account, and name their key so that it can be replaced.
- Without the key, a code cannot be checked and the sign-in is refused.
- Recovery codes have 80 random bits and are stored as SHA-256. They do not need the key.
- Turning it on needs a password chosen by the owner, as for a change of email (ADR-006).

**Alternatives considered**
Codes by SMS or email: weaker, and a cost for each message. Passkeys: better against false sites, but they need a dependency; they can be added beside this. A reset by an administrator of the organization: it would open the other organizations of the account.

**Consequences**
- Someone who shows a code to a false site within its 90 seconds is still deceived.
- If the key is lost, everyone needs a recovery code or a reset.
- Turning on the rule of an organization shuts out at once the members who have no second factor.
- `LoginUseCase` and both `AuthController` need more arguments, and `AccountMailerInterface` has one more method.

**Migration / rollback impact**
One table and two columns. Going back signs the accounts in with the password alone, and forgets their secrets.

**Date**
2027-01-02
