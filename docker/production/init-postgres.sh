#!/bin/sh
set -eu
# New, empty pilot database only; never rotate or reset an existing role here.
export PLATFORM_RUNTIME_PASSWORD="$(cat "${PLATFORM_RUNTIME_PASSWORD_FILE:-/run/secrets/pg_runtime_password}")"
psql --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" --set=ON_ERROR_STOP=1 <<'SQL'
\getenv runtime_password PLATFORM_RUNTIME_PASSWORD
CREATE ROLE platform_runtime LOGIN PASSWORD :'runtime_password' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
GRANT CONNECT ON DATABASE aiblue_platform TO platform_runtime;
GRANT USAGE ON SCHEMA public TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO platform_runtime;
SQL
unset PLATFORM_RUNTIME_PASSWORD
