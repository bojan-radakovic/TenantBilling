#!/usr/bin/env bash
# Creates the database and its roles. The PostgreSQL image runs this once, on an empty
# data directory. The tests use the same script.
set -euo pipefail

: "${BILLING_OWNER_PASSWORD:?is not set}" "${BILLING_APP_PASSWORD:?is not set}"

psql --set ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
  --set owner_password="$BILLING_OWNER_PASSWORD" --set app_password="$BILLING_APP_PASSWORD" <<'SQL'
-- Owns the schema and runs the migrations. Row-level security does not bind the owner of a table,
-- so the service must never use this role.
CREATE ROLE billing_owner LOGIN PASSWORD :'owner_password';
-- Used by the service. The migrations give it only the privileges it needs.
CREATE ROLE billing_app LOGIN PASSWORD :'app_password';

CREATE DATABASE billing OWNER billing_owner;
REVOKE ALL ON DATABASE billing FROM PUBLIC;
GRANT CONNECT ON DATABASE billing TO billing_app;
SQL
