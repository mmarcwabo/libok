# Libok kernel

Libok is an API-first PHP starter. Clone it, migrate, and grow a product (CRM, stock, case file, …) without deleting leftover LMS domain.

HTML Bootstrap screens are a **demo adapter**. JSON under `/api/v1` is the interface.

## Core (keep this)

These belong in every product:

- HTTP pipeline (request id, CORS allow-list, security headers, JSON body, audit)
- Envelope `{success, data, message}` / `{success, false, message, code}`
- PHP-DI, Doctrine migrations, UUID ids
- Cookie JWT auth; roles loaded from the database, not from token claims
- Clean state per request: the tenant context and Doctrine's loaded records are cleared first
- Health `live` / `ready`, JSON logs on stderr
- Uploads with MIME + path checks
- Mail port, filesystem queue, transactional outbox, `bin/libok worker`
- Idempotency keys on create-once POSTs
- One transaction per API request: the change, its audit entry, its outbox events and its idempotency key are saved together, or not at all when the answer is not 2xx
- OpenAPI (`docs/openapi-v1.yaml`) checked in CI

## Modules (optional)

Turn these on only when the product needs them:

| Module | What it is |
|---|---|
| Tenancy | `Organization` + membership + `TenantFilter` + `X-Organization` + row-level security on PostgreSQL |
| HTML demo | Sign-in, with the same sessions as the API, and user screens under `/` |
| Sample `Item` | Tenant-owned CRUD at `/api/v1/items` so a new clone is not empty |

Tenancy is a module, not a hidden global. If you are single-tenant, leave organizations unused and do not put `tenant` on routes.

## Roles and permissions

What a person may do comes from their membership of the current organization, read again on each request. There are two separate questions:

- **Permission**: may they do this at all? For example `items.update`.
- **Rank**: may they do it to this person or role? `owner` > `admin` > `manager` > `member`.

Permissions are listed in `config/permissions.php`, each with the lowest built-in role that has it. There are no wildcards. Each organization can add its own roles (`/api/v1/roles`): a name, a level below owner, and a list of permissions. The level is a rank only: it brings none of the permissions of the built-in role of that name. It cannot change afterwards.

| Rule | Effect |
|---|---|
| Nobody gives a permission they do not have | Applies to creating, changing and assigning roles, built-in ones too |
| People and roles can be managed only from a strictly higher rank | Equal or higher: 403. So nobody changes their own role |
| Choosing a role needs `roles.assign` | Without it, a new member becomes `member` |
| A role that members still have cannot be deleted | 409 |
| `roles` sets platform roles, at creation only | Anything above `member` needs a platform administrator (`super_admin`) |
| `DELETE /users/{id}` ends the membership | The account is kept, and a custom role is taken back |
| The name belongs to the account | An organization can change it only if the person is in no other organization and has no platform role above `member` |
| The email belongs to the person | Nobody else can change it, not even a platform administrator |
| User or role of another organization | Same answer as an unknown id |

### Adding a permission

1. Add it to `config/permissions.php`. The built-in roles from that level up have it at once, in every organization. Custom roles do not.
2. Put it on the route: `[...$tenant, 'permission:invoices.read']`. A name that is not in the list stops the application at start. `idempotency` goes after it.

`RoutePermissionTest` fails for a route without a permission, unless it is on the short reviewed list in that test.

`GET /me/organizations` and `GET /me/permissions` are for a switch screen and for hiding menus. They protect nothing.

A platform administrator who sends `X-Organization` manages the users and roles of that organization, member or not. Routes with the `tenant` middleware, such as items and uploads, still need a membership, although `/me/permissions` lists every permission for them. Without the header they work on all accounts, and `DELETE` then deletes the account. The HTML user screens work on all accounts, so only platform administrators can open them.

## Invitations

An invitation lets someone join an organization, or return to one. `POST /users` still creates an account directly, but refuses an email that already exists.

1. `POST /invitations` with an email, and a role if the caller has `roles.assign`. Needs `users.invite`. The answer never tells whether the email has an account elsewhere.
2. The worker (`bin/libok`) makes a secret, stores only its hash, and sends the link: `FRONTEND_URL/invitations/accept#token=...`. It is valid for 7 days and works once.
3. The page at that address sends the token to `POST /invitations/lookup`, which tells whether an account exists, then to `POST /invitations/accept`:

| Who | What they need |
|---|---|
| No account yet | A name and a password. They sign in afterwards |
| Has an account | To be signed in with the invited email, otherwise 403 `invitation.sign_in_required` |
| Left the organization | The same. They get the invited role, not the one they had |
| Suspended in the organization | Refused |

- Whoever invited answers for it. If they leave, are suspended, or may no longer give that role, the link stops working. Someone else can send it again and then answers for it.
- Creating the account with `POST /users`, or removing the person, closes an open invitation for that email.
- Sending again cancels the previous link. At most 5 emails a day per address and 200 per organization.
- Cancelled, expired, used and unknown links get the same answer: 404 `invitation.unusable`.
- The password of an existing account must have been chosen by its owner, otherwise 403 `invitation.own_password_required`. See [Accounts and sessions](#accounts-and-sessions).
- A custom role cannot be deleted while an invitation uses it.
- To change the text, language or address of the email, bind another `InvitationMailerInterface` in `config/services.php`.

## Accounts and sessions

Links go out by email through the worker, like invitations: the secret is made when the email leaves and only its hash is stored. Each link works once, and a new one cancels the one before. They need `FRONTEND_URL`, a mail server and a running worker. **Without them, nobody who signs up can sign in.**

| Link | Page of the front end | The page sends the token to | Valid |
|---|---|---|---|
| Confirm a sign-up | `/email/confirm` | `POST /auth/email/confirm` | 24 hours |
| Forgotten password | `/password/reset` | `POST /auth/password/reset`, with the new password | 1 hour |
| New email address | `/account/email` | `POST /me/email/confirm`, signed in | 24 hours |

An unknown, used, replaced or expired link gets 404 `account.link_unusable`. No link signs anyone in.

**Sign-up.** Until the email is confirmed, signing in with the right password answers 403 `auth.email_not_confirmed`. `POST /auth/email/resend` sends the link again. Accounts created by `POST /users` or an invitation, and those from before this version, have nothing to confirm.

**Forgotten password.** `POST /auth/password/forgot` always gives the same answer, with or without an account. A reset ends every session, confirms the email and cancels a pending change of email. At most 3 of these emails an hour are sent to an address, and 3 of each other kind, so one kind cannot use up another; requests beyond that send nothing, and the caller is not told.

**Change of password or email.** `POST /me/password` and `POST /me/email` need the current password (403 `account.wrong_password`). A new password ends the other sessions. A new email counts once its link is opened by the same person, signed in; the previous address is told.

**Who chose the password.** An administrator who used `POST /users` knows the password they gave. Such an account works in that organization, but cannot change its email (403 `account.own_password_required`) or accept an invitation until its owner sets a password through the emailed link. Changing it while signed in does not count, because whoever knows it could do that too. Accounts from before this version must do it as well: nobody knows who chose their password. So must whoever changed their email, before the next invitation or change.

**Sessions.** One sign-in is one row in `user_sessions`, whatever the number of times its tokens are renewed. Every access token names its session, and each request checks it, so ending a session works at once.

- `GET /me/sessions` lists them, `DELETE /me/sessions/{id}` ends one, and `DELETE /me/sessions` ends all but the current one.
- A refresh token works once. Used again within 10 seconds, as two tabs do, it gets 409 `auth.session_just_renewed`: keep the cookies and try the request again. Used later, it was copied: the session ends for both holders, and `security.session_token_reused` is in the audit log.
- In code, lock the account (`findForUpdate`) before changing its sessions or links.
- To keep something although the request is refused, put a callable in the request attribute `TransactionMiddleware::AFTER_REFUSAL`.

To change the texts, language or addresses of the emails, bind another `AccountMailerInterface` in `config/services.php`.

## Two-factor sign-in

Needs `APP_ENCRYPTION_KEY`: 64 hexadecimal characters, made with `php -r "echo bin2hex(random_bytes(32));"`. Back it up apart from the database.

**Turn it on**, signed in:

1. `POST /me/two-factor/start` with `current_password` gives `otpauth_uri`, which the front end draws as a QR code, and `secret` to type instead.
2. `POST /me/two-factor/confirm` with `two_factor_code`, within an hour, turns it on. It gives 8 recovery codes, shown once. The other sessions end and the person gets an email.

The password must have been chosen by the owner of the account (403 `account.own_password_required`): otherwise whoever chose it could put their own phone on the account. `GET /me/two-factor` shows the state. `POST /me/two-factor/off` and `POST /me/two-factor/recovery-codes` need `current_password` and `two_factor_code`, which may be a recovery code.

**Sign in.** After the right password, `POST /auth/login` answers 401 `auth.two_factor_required` and sets the cookie `two_factor` for 5 minutes. No session is open yet. `POST /auth/two-factor` with `two_factor_code` gives the usual answer and cookies.

| Code | Meaning |
|---|---|
| 401 `auth.wrong_two_factor_code` | Wrong, or used before. Each code works once |
| 401 `auth.two_factor_expired` | Start again with the password |
| 429 `auth.two_factor_paused` | 5 wrong codes for this account within 15 minutes: a pause of 15 minutes. The right password does not reset the count. `security.two_factor_paused` is in the audit log |
| 503 `auth.two_factor_unavailable` | The key is missing, malformed or wrong: see the log. Recovery codes still work |

**Required by an organization.** An owner, or someone whose custom role from an owner has `organization.security`, sends `{"two_factor_required": true}` to `PATCH /organization/security`, from a session opened with a code. From then on, a session without one gets 403 `organization.two_factor_required` in that organization, platform administrators who name that organization included. Other organizations and the person's own account go on. `GET /me/organizations` says which ones require it.

**Required from platform administrators** with `PLATFORM_TWO_FACTOR_REQUIRED=true`, recommended in production: 403 `platform.two_factor_required` until they use it. They can still sign in to set it up. Without this setting, a platform administrator who names no organization manages all accounts with the password alone, also those of organizations that require two-factor sign-in. Any value other than false, 0, no, off or empty turns it on.

**Lost phone.** A recovery code replaces the app once. Without one, `php bin/libok two-factor:reset <email>` on the server turns it off, ends the sessions, tells the person and writes `security.two_factor_reset`. Check first that it is really them. A password reset does not turn it off, and no administrator of an organization can: others may use the account too.

**Replace the key.** Move the present key to `APP_ENCRYPTION_KEY_PREVIOUS`, set a new `APP_ENCRYPTION_KEY`, restart, and run `php bin/libok secrets:reencrypt`. When it reports nothing unreadable, remove the previous key. Old backups still need it.

In code, sign someone in with `TwoFactorSignIn::open()`, not `SessionService::open()`, which asks for no code. `SecretCipher` encrypts any other secret the application must read again; give it a context that names the row.

## Protection of sign-in and requests

**Origin.** A request that changes something and carries cookies must say that it comes from this site, `CORS_ORIGIN`, `APP_URL` or `FRONTEND_URL`, otherwise it gets 403 `http.origin_refused`. Browsers say it by themselves. A script that uses the cookies must add an `Origin` header. Without cookies, a request that states no origin goes on, so webhooks work; one that states another site is refused. New groups of routes need the `origin` middleware.

**Guessed passwords.** After 10 failed sign-ins for one email within 15 minutes, from any addresses, sign-in for it pauses for 15 minutes: 429 `auth.sign_in_paused`. The 15 minutes start with the first failure. An email without an account gets the same answer. Anyone can cause a pause, so it does not touch sessions already open, and a password reset ends it. `security.sign_in_paused` in the audit log names the email and the last address.

| Limit, per 15 minutes | Counted by |
|---|---|
| 20 sign-ins, 20 second steps, 20 refreshes | Address |
| 10 registrations, and 10 of each password, email or invitation link route | Address |
| 10 checks of the current password, 5 wrong two-factor codes | Account |
| 100 uploads | Person |

`/api` and `/api/v1` share their counts. Each IPv6 address counts by itself, although one visitor may have many.

**Behind a proxy**, set `TRUSTED_PROXIES` to its addresses or ranges. Limits, sessions and the audit log then see the visitor, from `X-Forwarded-For`, and `X-Forwarded-Proto` is believed. Without it every visitor has the address of the proxy and shares its limits. Never list an address that visitors can use themselves: they could claim any other. The proxy must drop headers with underscores such as `X_Forwarded_For`, which PHP reads as the real one (nginx does by default). `X-Forwarded-Host` is never believed, so a proxy must pass the `Host` of the visitor, or `APP_URL` must be set.

Counts are in `storage/cache/app`. Several web servers count separately until `CacheStoreInterface` is bound to a cache they share; each one added multiplies the limits.

## Tenant-safe lookups

PHP may keep running between requests (workers, FrankenPHP, Swoole). In a repository for a tenant-owned entity:

- Look up by id with a query, as `DoctrineItemRepository::findById` does. `EntityManager::find()` returns a record already in memory **without** applying `TenantFilter`.
- Do not keep entities in services between requests. They are detached when the next request starts.
- Doctrine closes the entity manager when a write fails in the database. `ReopeningEntityManager` opens a new one at the end of the request or job. Inject `EntityManagerInterface`, and do not keep the result of `getRepository()` in a property: it belongs to the closed one.
- `OrganizationMembership` is not covered by the filter. Name the organization in every query.

In production, Doctrine's metadata, SQL and proxies are cached in files. `MappingFingerprint` names the folders after the mapping as loaded, the Doctrine version and the code of `TenantFilter`. If you add another filter or a custom DQL function, pass its class too: its SQL is cached.

Map dates as `datetimetz_immutable`, and pass `Types::DATETIMETZ_IMMUTABLE` when a date is a query parameter. Without it PostgreSQL reads the value in the session time zone.

## Isolation by the database

On PostgreSQL there are two barriers. `TenantFilter` adds the organization to Doctrine queries. Row-level security then refuses any other row, even to raw SQL with no condition. Keep both.

`TenantConnection` tells PostgreSQL who is acting, at the start of each transaction. The setting ends with the transaction. So:

- **Outside a transaction, no tenant row is visible or writable.** API routes have one. In jobs, commands and HTML screens, use `EntityManagerInterface::wrapInTransaction()`.
- No organization set means no rows, never all rows.
- A row can never change organization.

### Adding a tenant table

1. Entity: `use OrganizationOwned;`. The column is mandatory.
2. Migration: create the table with a foreign key from `organization_id` to `organizations`, then call `$this->protectTenantTable('my_table')`.
3. Add the table to `RowLevelSecurityTest::TENANT_TABLES`. The test fails for any table with an `organization_id` and no forced policy.

### Referring to another tenant table

A foreign key on the id alone would accept another organization's row, because foreign keys ignore policies. Include the organization, as `ItemNote` does:

```sql
CREATE UNIQUE INDEX uniq_items_organization_id ON items (organization_id, id);
-- in item_notes
FOREIGN KEY (organization_id, item_id) REFERENCES items (organization_id, id) ON DELETE CASCADE
```

On the entity, keep the id in a plain column and declare `#[TenantReference(column: 'item_id', target: Item::class)]`. `composer schema-validate-db` then checks the key.

### Jobs and events

Outbox events and jobs record the current organization. The worker enters it before each one and clears everything after it, also after an error. Queueing for another organization is refused. In a request, prefer the outbox: a job in the filesystem queue is not removed if the request is rolled back.

### Work across organizations

Only through `CrossOrganizationAccess`, one method per case. Each use is written to the log and to the audit log, also when the request is then refused.

| Case | Opens |
|---|---|
| `outbox_dispatch` | Pending events, to take the next one |
| `invitation` | The one invitation whose secret the caller knows |
| `account_usage` | The memberships of one person: is this account used elsewhere? |
| `account_event` | Rows of no organization only, such as the audit entry of a sign-in. Not a view of other organizations, so it is not audited itself |

A new case needs an enum value, its own narrow policy and an ADR.

### Later migrations

Policies also apply to the owner. A migration that changes rows of a tenant table sees none until it runs `ALTER TABLE ... NO FORCE ROW LEVEL SECURITY`. Put `FORCE` back in the same migration.

### Limits

- This protects against a forgotten condition, not against SQL injection: injected SQL can change the setting. Keep using parameters.
- `users`, `user_sessions`, `refresh_tokens`, `account_tokens` and `organizations` have no policy. They are needed before an organization is known. Lists of users must go through memberships. Deleting an account also ends its memberships in every organization; only a platform administrator can do it through the API.
- MySQL and SQLite have only the PHP filter.
- A failed request leaves no idempotency key: a retry runs it again.
- Files are not part of the transaction: if an upload is rolled back, its file stays on disk.

## What does not belong here

Product domain (invoices, stock moves, courses, …) lives in the **product repo**. Kernel improvements come back as PRs to libok.

`Item` is a sample. Replace it with your aggregate; copy the pattern (use case → resource → tenant filter → isolation tests), not the noun.

## Growing a product

1. Tag or copy this kernel (`v0.1.0` or later).
2. Keep `/api/v1` and the envelope.
3. Add entities and use cases for your domain.
4. If two customers must not see each other’s rows, keep the tenancy module and isolation tests.
