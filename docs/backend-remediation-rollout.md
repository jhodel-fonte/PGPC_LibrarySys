# Backend remediation rollout

These are operator instructions, not actions already performed. The implementation
does not deploy itself, move existing production files, or rotate credentials.
Use the checklist in `backend-remediation-plan.md` for implementation/test status.

## Before switching code

1. Back up PostgreSQL, uploaded files, and the protected environment/configuration.
   Verify a restore in a separate environment. Keep the old application image or
   checkout and its storage intact until the new version is verified.
2. Put the site in maintenance mode and stop both queue workers and the scheduler.
   Do not let old workers run against the new RLS policies: old code does not set
   the required database identity. Wait for active imports/jobs to finish or stop
   them using the existing maintenance procedure.
3. Review fine API consumers. `/api/v1/fines/*` now requires an authenticated web
   session. Students can read their own data; authorized fine-management staff can
   perform broader lookups. The response fields remain unchanged. No anonymous
   integration key or new external login endpoint is introduced by this change.

## Storage and documents

1. For Docker, copy existing application `storage` into the new `appstorage`
   volume before relying on it. The web, default queue, import queue and scheduler
   share this volume. Do not recreate/delete the only container holding uploads
   before copying and verifying its files. Do not delete the PostgreSQL volume.
2. With the new code installed and workers stopped, preview legacy document work:

   ```sh
   php artisan verifications:privatize
   ```

3. Resolve missing/nonstandard/conflicting paths before proceeding. After backup,
   apply the migration:

   ```sh
   php artisan verifications:privatize --apply
   ```

   The command copies into private storage, compares SHA-256 hashes, and removes
   the public copy only after verification. It is safe to rerun. Its preview does
   not modify files. New uploads already use private storage.
4. Install the updated Nginx configuration, including the deny rule for
   `/storage/verifications/`. Test configuration before reloading Nginx. Existing
   native maintenance updates do not automatically replace installed server files.
   Other web servers must enforce the equivalent denial of legacy public URLs.
5. Verify an authorized owner/reviewer can view a document through
   `/verification-documents/{student}` and a guest/unrelated student cannot. A
   legacy file not yet migrated intentionally has no public fallback.

## Database policy migration

1. Install the new application identity code before applying
   `2026_11_27_000001_require_explicit_circulation_rls_identity.php`. Run migrations
   using the deployment's migration/owner credentials, not an unprivileged runtime
   role. Never edit an already-applied migration to achieve this rollout.
2. Check the actual runtime PostgreSQL role. Loan/fine RLS applies to
   `web_app_user`; table owners, superusers and roles with `BYPASSRLS` bypass those
   restrictions. Do not describe an owner/superuser deployment as database-isolated.
   Verify runtime table/sequence grants and use a separate migration identity.
3. The new code establishes a scoped request identity and restores it afterwards.
   Students read their own loan/fine rows. Staff use their staff identity. Console
   workers use an explicit trusted system identity. Waitlist allocation uses a
   narrow system scope so capacity checks include every waiting student.
4. Missing request identity denies access. Verify this using a non-owner runtime
   connection, not only the migration owner. Verify request/system scope restores
   correctly on both successful and failed operations.
5. Do not roll application code back while leaving the new policies installed.
   Coordinate code and migration rollback under maintenance; rolling this migration
   back restores the previous missing-role allowance and weakens isolation.
6. Historical migrations created example role passwords. Check for those defaults
   and arrange credential rotation through the existing secure deployment process.
   No credentials have been rotated or printed by this implementation.

## Starting and checking the stack

- Rebuild images from the new Docker context. `.dockerignore` excludes local
  secrets, private storage, SSL keys, Git history and host dependencies. Previously
  built images must be handled separately; rebuilding does not erase old copies.
- Run the tools-profile migration service with owner credentials first (see below).
  Web initializes shared storage/cache; workers wait for its health check and do
  not independently run migrations or clear shared caches.
  PostgreSQL's published port is bound to loopback.
- Start both queues and the scheduler with the new code. Verify the configured
  database queue uses the same database connection as loan reminder markers.
  Reminder scheduling fails explicitly if those connections differ.
- Check a student login, staff login, status-only deactivation, own-profile edit,
  checkout, return, reservation cancellation/extension, private document preview,
  small import, and queued export download.
- Verify uploaded files survive container recreation and an export created by the
  worker is readable by the web container. Keep production test messages disabled;
  use fake transports in tests and the authorized console workflow when needed.
- Reopen the site only after these checks. Record deployed commit, migrations,
  storage/document verification and any unresolved operational work.

## Verification limits

SQLite regression tests and disposable PostgreSQL tests verify application
behavior. Synthetic query plans do not establish production latency. Docker Compose
syntax validation is not an image build or a storage recreation test. Record the
actual checks run in the remediation plan and leave unavailable checks pending.


## Reproducing isolated PostgreSQL verification

1. Use a local PostgreSQL installation to initialize a new temporary cluster in a
   directory named `pgpc-audit-<32 lowercase hex characters>`, with its data in a
   `data` subdirectory. Use the isolated superuser `pgpc_audit_admin`, UTF-8,
   trust authentication only inside this temporary loopback-only cluster, and a
   free high port. Never reuse the installed service's data directory.
2. Start that temporary server bound to `127.0.0.1`; create `pgpc_audit_test` on
   its explicit port. On Windows launch background helpers hidden; avoid waiting
   on the entire server process tree when starting `pg_ctl`.
3. Set `PGPC_PG_TEST_ROOT` to that temporary cluster directory and
   `PGPC_PG_TEST_PORT` to its port. Run:

   ```text
   php -d memory_limit=512M tests/Postgres/run.php
   ```

   The harness verifies the server's actual data directory, database and port
   before migrating. It overrides application database settings and fakes
   notifications. The loan query plan is written beneath the temporary directory.
   This command intentionally creates fixtures and policies only in that cluster.
4. Stop the same temporary server using `pg_ctl -D <temporary data directory>
   -m fast -w stop`. Retain its log/plan for review or remove only the verified
   temporary directory afterwards. Do not stop the installed PostgreSQL service.


## Separate Docker database identities (2026-11-28)

The web and worker services now connect as `web_app_user`. Set distinct
`DB_MIGRATION_USERNAME` and `DB_MIGRATION_PASSWORD` for the database owner;
`DB_PASSWORD` is the runtime password. Never reuse owner credentials for runtime.
Fresh PostgreSQL volumes run `docker/provision-roles.sh` before migrations,
so historical migrations cannot install their old predictable role passwords.
The unused legacy `db_admin_user` is created without login on fresh installations.
No deployed role password is changed by these source changes.

Existing volumes do not run init scripts. An operator must review role flags,
owner membership and existing passwords, and provision the runtime role before
switching services. `web_app_user` must not own application tables, be a member
of an owner role, or have SUPERUSER/BYPASSRLS. Back up first; do not initialize
or replace an existing volume to obtain these changes.

With services stopped for the coordinated rollout, build the image, start the
database, then run `docker compose --profile tools run --rm migrate` as the
owner before starting web/queues/scheduler. Web startup no longer migrates with
runtime credentials. The forward grant migration covers later tables and
sequences and future objects created by this same migration owner. Review
grants after changing migration owners. RLS still controls circulation rows.


## Export bounds

Catalog and student exports read batches of 200 rows. XLSX cells use a private,
per-workbook disk cache that is removed on completion or failure. The writer still
keeps coordinate and shared-string indexes in memory; exports reject more than
50,000 total rows (including headings) rather than publishing partial data.
The notification instructs the user to narrow filters. Very large unfiltered
exports would require a streaming writer in a separate future change.


For non-Docker PostgreSQL installations, an administrator must provision both
roles before the first `php artisan migrate`: `web_app_user` with a chosen secure
password and NOSUPERUSER/NOBYPASSRLS/NOCREATEDB/NOCREATEROLE/NOINHERIT, and
`db_admin_user` with NOLOGIN. The migration preflight refuses missing roles
before historical migrations can create predictable passwords. This preflight
does not rotate or disable existing credentials. Existing deployments still
require the operator role/ownership/password review above.
