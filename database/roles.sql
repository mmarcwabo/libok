-- Creates the two database roles. Run once per database, as an administrator, before the
-- first `composer migrate`:
--
--   psql -d libok -v owner=libok_owner -v app=libok_app -f database/roles.sql
--
-- Then set both passwords interactively (they are never in this file):
--
--   \password libok_owner
--   \password libok_app
--
-- It can be run again. On an existing installation it also hands the tables of the public
-- schema to the owner role, so the role used until now no longer owns them.
\set ON_ERROR_STOP on

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE', role)
FROM unnest(ARRAY[:'owner', :'app']) AS role
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = role)
\gexec

SELECT format('GRANT CONNECT ON DATABASE %I TO %I, %I', current_database(), :'owner', :'app')
\gexec

REVOKE CREATE ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO :"owner";

SELECT format('ALTER TABLE public.%I OWNER TO %I', tablename, :'owner')
FROM pg_tables WHERE schemaname = 'public'
\gexec
