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
- OpenAPI (`docs/openapi-v1.yaml`) checked in CI

## Modules (optional)

Turn these on only when the product needs them:

| Module | What it is |
|---|---|
| Tenancy | `Organization` + membership + `TenantFilter` + `X-Organization` |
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
- Doctrine closes the entity manager when a write fails in the database, and it cannot be reopened. A long-running runner must then build a new application (`config/app.php`), otherwise every later write fails with 500. Check `EntityManagerInterface::isOpen()` after each request. Libok ships no such runner yet; PHP-FPM is not affected.
- `OrganizationMembership` is not covered by the filter. Name the organization in every query.

Map dates as `datetimetz_immutable`, and pass `Types::DATETIMETZ_IMMUTABLE` when a date is a query parameter. Without it PostgreSQL reads the value in the session time zone.

## What does not belong here

Product domain (invoices, stock moves, courses, …) lives in the **product repo**. Kernel improvements come back as PRs to libok.

`Item` is a sample. Replace it with your aggregate; copy the pattern (use case → resource → tenant filter → isolation tests), not the noun.

## Growing a product

1. Tag or copy this kernel (`v0.1.0` or later).
2. Keep `/api/v1` and the envelope.
3. Add entities and use cases for your domain.
4. If two customers must not see each other’s rows, keep the tenancy module and isolation tests.
