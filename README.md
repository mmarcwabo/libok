# Libok

An API-first PHP kernel with an optional Bootstrap HTML adapter.

JSON under `/api/v1` is the primary interface. The HTML login and user screens are a demo client of the same use cases. See [docs/KERNEL.md](docs/KERNEL.md) for core vs module.

## Requirements

- PHP >= 8.1
- Composer
- A database (PostgreSQL recommended; MySQL and SQLite are supported)

## Create a project

```bash
composer create-project --repository='{"type":"vcs","url":"https://github.com/mmarcwabo/libok.git"}' libok/libok my-app
cd my-app
cp .env.example .env
```

Or clone a tagged release:

```bash
git clone --branch v0.1.0 https://github.com/mmarcwabo/libok.git my-app
cd my-app
composer install
cp .env.example .env
```

Set `DB_*`, `CORS_ORIGIN`, and `JWT_SECRET` (at least 32 random bytes) in `.env`. `JWT_ALGORITHM=HS384` needs 48 bytes and `HS512` needs 64. `STORAGE_PATH` defaults to `storage/` when empty.

On PostgreSQL, create the two [database roles](#database-roles) first. Then:

```bash
composer migrate
composer test
composer serve
```

Open `http://localhost:8000` for the HTML demo, or:

```bash
curl http://localhost:8000/api/v1/health/live
curl http://localhost:8000/api/v1/health/ready
curl -c cookies.txt -H "Content-Type: application/json" -d "{\"name\":\"Ada\",\"email\":\"ada@example.test\",\"password\":\"password123\"}" http://localhost:8000/api/v1/auth/register
php bin/libok worker --once   # sends the confirmation link: open it, or send its token to /auth/email/confirm
curl -c cookies.txt -H "Content-Type: application/json" -d "{\"email\":\"ada@example.test\",\"password\":\"password123\"}" http://localhost:8000/api/v1/auth/login
curl -b cookies.txt http://localhost:8000/api/v1/me
# A change with cookies must say where it comes from, as browsers do:
curl -b cookies.txt -X POST -H "Origin: http://localhost:8000" http://localhost:8000/api/v1/auth/logout
```

Mail is written to the outbox on register. A worker sends it through `MAIL_*`, with links to `FRONTEND_URL`. A new account cannot sign in before its email is confirmed, so in development use a local mail catcher such as Mailpit (`MAIL_PORT=1025`):

```bash
php bin/libok worker --once
```

API contract: [docs/openapi-v1.yaml](docs/openapi-v1.yaml). Sample tenant-owned resource: `GET/POST /api/v1/items`, `GET/PATCH/DELETE /api/v1/items/{id}` (send `X-Organization` after you join an organization).

## Database roles

On PostgreSQL the database itself refuses rows of another organization (row-level security). That only works if the application does not own the tables, so there are two roles:

| Role | Settings | Used by | Rights |
|---|---|---|---|
| `libok_owner` | `DB_MIGRATION_USER`, `DB_MIGRATION_PASSWORD` | `composer migrate`, `bin/doctrine` | Owns the tables |
| `libok_app` | `DB_USER`, `DB_PASSWORD` | Web and worker | Reads and writes rows, within the policies |

Create them once per database, as an administrator, before the first migration:

```bash
createdb libok
psql -d libok -v owner=libok_owner -v app=libok_app -f database/roles.sql
psql -d libok -c '\password libok_owner'
psql -d libok -c '\password libok_app'
```

The migration stops if the application role is missing, owns tables, or could bypass the policies (superuser, `BYPASSRLS`, `CREATEROLE`, or member of such a role). It also replaces the rights that role had on the kernel's tables, and removes `TRUNCATE` on all tables. `/api/v1/health/ready` answers 503 if the role is unsafe; with `APP_DEBUG=true` it says why.

### Upgrading a database that holds data

1. Back up, and stop the web server and workers.
2. Run `database/roles.sql` as above. It hands the existing tables to the owner role. To keep your present role for the application, pass it as `app`; it must not be a superuser.
3. Set the four variables and run `composer migrate`.

There is no cache to clear. Doctrine's caches in `storage/cache/doctrine` and `storage/cache/proxies` get a new folder when the entity mapping changes, so the new version never reads the old ones. You can delete folders left by earlier versions at any time.

Accounts and sessions, when coming from a version before `user_sessions`:

- Everyone signs in again once.
- Scripts that use the cookies must send an `Origin` header for every change.
- Behind a reverse proxy, set `TRUSTED_PROXIES`.
- For two-factor sign-in, set `APP_ENCRYPTION_KEY` and back it up apart from the database. Set `PLATFORM_TWO_FACTOR_REQUIRED=true` once your platform administrators use it.
- Set `FRONTEND_URL` and `MAIL_*`, and keep a worker running: new sign-ups must confirm their email. Existing accounts need not.
- Existing accounts must choose a password through "forgotten password" before they accept an invitation or change their email.
- Add the three pages that receive links to your front end: see "Accounts and sessions" in [docs/KERNEL.md](docs/KERNEL.md).

Rows without an organization:

- **Items**: the migration stops, changes nothing and tells you how many there are and how to find them. Give each one an organization or delete it, then run it again. It never guesses.
- **Audit entries and outbox events**: kept. No organization can read them. The worker still publishes the events.
- **Idempotency keys** saved with an organization name instead of its id: deleted. They expire after a day anyway.

Uploads need an organization and the `files.upload` permission. An account that belongs to no organization can no longer upload.

MySQL and SQLite have no row-level security: there, only the PHP filter separates organizations.

## Quality

```bash
composer test
composer phpstan
composer cs
composer schema-validate
```

Tests use in-memory SQLite. Isolation by the database is proven on PostgreSQL only. Create an empty database whose name ends with `_test` (the tests drop everything in it) and its two roles, then:

```bash
DB_HOST=127.0.0.1 DB_NAME=libok_test DB_PASSWORD=... DB_MIGRATION_PASSWORD=... \
DB_FIXTURE_USER=postgres DB_FIXTURE_PASSWORD=... composer test-pgsql
```

`DB_FIXTURE_USER` is a superuser of the test server. It only prepares and inspects data: the application under test connects as `libok_app`.

CI runs both on PHP 8.3, with PostgreSQL 16. `composer schema-validate-db` compares the mapping with a migrated database, and `composer audit --abandoned=report` checks for vulnerabilities.

`composer migrate` is the only supported way to change schema — do not run `orm:schema-tool:update` in production.
