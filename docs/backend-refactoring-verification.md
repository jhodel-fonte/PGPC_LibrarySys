# Backend refactoring verification

This change separates page state from read queries and business workflows.
`app/Queries` returns loaded results, paginators, and numeric aggregates.
`app/Services` owns authorization, validation, locks, files, and coordinated writes.
The interfaces and metric definitions are in [backend contracts](backend-refactoring-contracts.md).
The legacy, unrouted `AnalyticsCirculation` component delegates to the current
analytics page instead of maintaining fabricated fallback metrics. Current
routes remain unchanged. MARC persistence now requires an authorized actor and
the existing TEXT-column migration; it never repairs schema or truncates records
during an import.

## Local verification

The final local run on 14 December 2026 passed **359 tests / 1,486 assertions**
and syntax checks for **629 PHP files**. The separate employee page check passed
at **256 MB**. PostgreSQL runtime-role and concurrency checks passed, including
authorized MARC writes and cancelled imports. See the recorded
[test results](verification/backend-refactoring-test-results.json) and
[PostgreSQL results and execution plan](verification/backend-refactoring-postgres-results.json).

Use installed dependencies and PHP 8.4 to match the container:

```sh
php tests/lint.php
php vendor/bin/phpunit --no-progress
python tests/employee-login-memory.py
python tests/Postgres/run-local.py
```

The PHPUnit configuration enforces an isolated in-memory SQLite database and a
512 MB memory limit. The separate employee page check uses 256 MB and disables
the suite's memory override. HTTP requests are faked or prohibited; transports
use test configuration. No production database is used.

The PostgreSQL runner requires Python and PostgreSQL server/client binaries.
Set `PG_BIN` when those tools are absent from `PATH`, and `PHP_BINARY` when the
PHP executable needs an explicit path. It creates a uniquely named temporary
cluster, binds it to loopback on an available port, verifies its database name,
port, and data directory, and removes it after shutdown. It never uses the
application's configured PostgreSQL database.

The harness covers checkout capacity, checkout/reservation races, account
deletion versus checkout, duplicate returns and payments, waitlist allocation,
reservation expiration, runtime-role RLS, identity restoration, and immutable
audit grants. It prints a synthetic PostgreSQL execution plan. The current
loan lookup uses the existing `loans_history_cursor_idx`; no speculative index
was added. Synthetic plans establish correctness and access paths, not
production latency. Re-measure with production-like volumes before adding
indexes.

CI runs syntax checks, PHPUnit, the employee memory check, and the disposable
PostgreSQL harness in `.github/workflows/backend.yml`.

## Deployment requirements

These are operator steps; this implementation does not deploy or repair data.

1. Back up the database and private/public storage. Coordinate worker and
   scheduler shutdown with the existing rollout procedure.
2. Apply forward migrations with the migration owner, including
   `2026_12_14_000001_extend_action_audit.php`. Existing audit entries receive
   business/success defaults, and authentication/security entries may have no
   subject.
3. Verify `web_app_user` is a non-owner with no superuser, BYPASSRLS, or owner-role
   membership. Confirm it cannot update, delete, or truncate `audit_logs` after
   any broad runtime grant. Audit insertion remains allowed.
4. Restart all workers with this code. Imports and exports require the database
   queue to share the state changes' database connection. Worker permissions
   are checked against the initiating actor again when a job executes.
5. Share storage between web and workers. Private cover drafts expire after one
   hour; the scheduled `catalog:prune-cover-drafts` command removes drafts older
   than two hours. Existing covers remain referenced until replacement commits.
6. Smoke-test staff/student login, catalog creation/editing, checkout/return,
   payment, import cancellation, export download, and administrator-only audit
   filters. Review audit events in Manila time.

No shared JSON summary, persistent summary cache, log-retention change, production
data repair, or sequence repair on web requests is introduced. If sequences
need recovery after an external restore, an operator must compare sequences
with their owning tables and repair them under maintenance using owner
credentials. Preserve existing fine rules, routes, API shapes, and historical
records.
