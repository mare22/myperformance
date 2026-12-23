#!/bin/sh
# The app's database role. The postgres image runs this once, on an empty data volume; for an
# existing cluster `./mp db-roles` runs it again in mp-postgres. Idempotent: run it as often as
# you like, it only ever converges on the state below.
#
#   POSTGRES_USER / POSTGRES_PASSWORD   the superuser, from secrets/postgres-admin.env. Only
#       this script and an operator's `./mp psql` (over the socket) use it; the app never sees
#       its password. Its password is (re)set from the file on every run.
#   MP_APP_DB_USER / MP_APP_DB_PASSWORD   the app's role (DB_USERNAME / DB_PASSWORD in api/.env):
#       LOGIN, and no SUPERUSER, CREATEDB, CREATEROLE, REPLICATION or BYPASSRLS. It owns the
#       public schema and every object in it, in both databases, so migrations and tests run
#       as it and nothing else.
#   POSTGRES_DB and MP_TEST_DB (mp, mp_test)   owned by the superuser; CONNECT and TEMPORARY
#       for the app's role only (revoked from PUBLIC, as are CONNECT and TEMPORARY on "postgres"
#       and "template1"; template0 takes no connections at all), so the app's role connects to
#       mp and mp_test and nowhere else.
#
# An extension the schema needs is created here, as the superuser, never by a migration: the
# app's role may not create one.
set -eu

: "${POSTGRES_USER:?}" "${POSTGRES_DB:?}" "${MP_APP_DB_USER:?}" "${MP_APP_DB_PASSWORD:?}"
TEST_DB="${MP_TEST_DB:-mp_test}"

if [ "$MP_APP_DB_USER" = "$POSTGRES_USER" ]; then
  echo "01-app-role: the app's role ($MP_APP_DB_USER) must not be the superuser" >&2
  exit 1
fi

psql_admin() {
  psql -X -q -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" \
    -v admin="$POSTGRES_USER" -v app="$MP_APP_DB_USER" "$@"
}

# The roles, and the test database.
psql_admin --dbname "$POSTGRES_DB" -v app_password="$MP_APP_DB_PASSWORD" \
  -v admin_password="${POSTGRES_PASSWORD:-}" -v test_db="$TEST_DB" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN', :'app')
 WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'app') \gexec
SELECT format('ALTER ROLE %I WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS INHERIT PASSWORD %L',
              :'app', :'app_password') \gexec
SELECT format('ALTER ROLE %I WITH PASSWORD %L', :'admin', :'admin_password')
 WHERE :'admin_password' <> '' \gexec
SELECT format('CREATE DATABASE %I OWNER %I', :'test_db', :'admin')
 WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'test_db') \gexec
-- the maintenance database and the template are the superuser's alone (CREATE DATABASE still
-- copies template1; only connecting to it is refused)
REVOKE CONNECT, TEMPORARY ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT, TEMPORARY ON DATABASE template1 FROM PUBLIC;
SQL

for db in "$POSTGRES_DB" "$TEST_DB"; do
  # Who may connect to the database at all.
  psql_admin --dbname "$POSTGRES_DB" -v db="$db" <<'SQL'
SELECT format('ALTER DATABASE %I OWNER TO %I', :'db', :'admin') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'db') \gexec
SELECT format('GRANT CONNECT, TEMPORARY ON DATABASE %I TO %I', :'db', :'app') \gexec
SQL

  # Inside it: the app's role owns the public schema and everything in it (extension members
  # excepted). ALTER TABLE carries the table's indexes and owned sequences along.
  psql_admin --dbname "$db" <<'SQL'
SELECT format('ALTER SCHEMA public OWNER TO %I', :'app') \gexec
REVOKE ALL ON SCHEMA public FROM PUBLIC;

-- Extensions the schema uses (the app's role may not create one):
--   pg_trgm   trigram indexes for the food search over the shared catalogue (foods.search_folded,
--             migration 2026_11_13_140000_shared_food_catalogue)
CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;

SELECT format('ALTER %s public.%I OWNER TO %I',
              CASE c.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW'
                             WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END,
              c.relname, :'app')
  FROM pg_class c
 WHERE c.relnamespace = 'public'::regnamespace
   AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
   AND c.relowner <> (SELECT oid FROM pg_roles WHERE rolname = :'app')
   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
\gexec

-- sequences no table column owns
SELECT format('ALTER SEQUENCE public.%I OWNER TO %I', c.relname, :'app')
  FROM pg_class c
 WHERE c.relnamespace = 'public'::regnamespace
   AND c.relkind = 'S'
   AND c.relowner <> (SELECT oid FROM pg_roles WHERE rolname = :'app')
   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i', 'e'))
\gexec

-- enums, domains, ranges and free-standing composite types (not a table's row type, not arrays)
SELECT format('ALTER %s public.%I OWNER TO %I', CASE t.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, t.typname, :'app')
  FROM pg_type t
 WHERE t.typnamespace = 'public'::regnamespace
   AND t.typtype IN ('e', 'd', 'r', 'c')
   AND (t.typtype <> 'c' OR (SELECT c.relkind FROM pg_class c WHERE c.oid = t.typrelid) = 'c')
   AND t.typowner <> (SELECT oid FROM pg_roles WHERE rolname = :'app')
   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
\gexec

SELECT format('ALTER ROUTINE %s OWNER TO %I', p.oid::regprocedure, :'app')
  FROM pg_proc p
 WHERE p.pronamespace = 'public'::regnamespace
   AND p.proowner <> (SELECT oid FROM pg_roles WHERE rolname = :'app')
   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
\gexec
SQL
done

echo "01-app-role: role $MP_APP_DB_USER owns $POSTGRES_DB and $TEST_DB (public schema)"
