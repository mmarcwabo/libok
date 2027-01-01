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

## Users and ranks

`/api/v1/users` works on the members of the current organization. Authority comes from the **membership** role there; platform-wide `admin` and `manager` roles give no access.

Ranks: `owner` > `admin` > `manager` > `member`.

| Rule | Effect |
|---|---|
| Owner, admin and manager can list and read all members | A plain member gets 403 |
| Creating, changing and removing need a strictly higher rank | Equal or higher rank: 403. This includes your own record |
| `role` sets the organization role | It must be below your own rank |
| `roles` sets platform roles, at creation only | Anything above `member` needs a platform administrator (`super_admin`) |
| `DELETE` ends the membership | The account is kept |
| Name and email belong to the account | An organization can change them only if the person is in no other organization and has no platform role above `member` |
| User of another organization | Same 404 as an unknown id |

A platform administrator who sends `X-Organization` acts in that organization, member or not. Without the header they work on all accounts, and `DELETE` then deletes the account. The HTML user screens work on all accounts, so only platform administrators can open them.

A person removed from an organization cannot be added back through this API: their email still exists (409). That needs an invitation flow.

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
