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
| HTML demo | Session login and user screens under `/` |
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
| Name and email belong to the account | An organization can change them only if the person is in no other organization and has no platform role above `member` |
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
- An administrator who created an account with `POST /users` may still know its password, and there is no way to change it yet. If that person then joins your organization, so can the administrator. Prefer invitations to `POST /users`.
- A custom role cannot be deleted while an invitation uses it.
- To change the text, language or address of the email, bind another `InvitationMailerInterface` in `config/services.php`.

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
- `users`, `refresh_tokens` and `organizations` have no policy. They are needed before an organization is known. Lists of users must go through memberships. Deleting an account also ends its memberships in every organization; only a platform administrator can do it through the API.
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
