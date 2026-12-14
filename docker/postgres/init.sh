#!/bin/sh
set -eu
psql --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" --set=runtime_password="$PLATFORM_RUNTIME_PASSWORD" --set=ON_ERROR_STOP=1 <<'SQL'
CREATE ROLE platform_runtime LOGIN PASSWORD :'runtime_password' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
GRANT CONNECT ON DATABASE aiblue_platform TO platform_runtime;
GRANT USAGE ON SCHEMA public TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO platform_runtime;
CREATE DATABASE aiblue_platform_test OWNER platform_migrator;
SQL
psql --username "$POSTGRES_USER" --dbname aiblue_platform_test --set=ON_ERROR_STOP=1 <<'SQL'
GRANT CONNECT ON DATABASE aiblue_platform_test TO platform_runtime;
GRANT USAGE ON SCHEMA public TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO platform_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE platform_migrator IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO platform_runtime;
SQL
