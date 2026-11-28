#!/bin/sh
(
set -eu
# Runs only for a new PostgreSQL volume, before historical Laravel migrations.
psql --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" --set=ON_ERROR_STOP=1 --set=runtime_password="$DB_RUNTIME_PASSWORD" <<'SQL'
CREATE ROLE web_app_user LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS PASSWORD :'runtime_password';
CREATE ROLE db_admin_user NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
SQL

)
