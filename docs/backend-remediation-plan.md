# Backend remediation plan

Updated: 2026-11-28 (Asia/Manila)

## Goal and current state

Fix the audited backend defects in small, verifiable stages. Keep the student
portal, staff workflows, catalog history, and existing data working throughout.

- Current phase: backend source fixes verified in isolated tests on 2026-11-28; deployment checks pending. Scope: pgpc-lib only.
- Agreed direction: Livewire delegates database operations to application classes;
  write services own transaction boundaries, and query classes own substantial
  read queries.
- Next action: follow backend-remediation-rollout.md for operator deployment checks. Do not automatically deploy, migrate production data, or rotate existing credentials.
- Planning baseline: branch `jho/dev`, commit
  `7d7350a963df363815cced0a09f90818c2ce4aa0`.
- Working tree was clean before creating this document.
- Backend root: `C:/Others/Capstone-1/pgpc-lib`.
- Mobile project is excluded by the latest user instruction. Do not edit it.

Read this document at the start of a continuation. Recheck Git status and the
relevant source before editing; this commit is a reference, not a reset target.
After each stage, record changes, validation, remaining issues, and the next step.
Keep unrelated user changes intact. Do not mark work complete based on syntax
checks alone.

## Review of the audit and the original plan

The loan, fine, and reservation foreign keys checked match the model relationships
and migration schema. In particular, `borrowing_transactions.school_id` references
`students.id`, not the printed `school_id_number`. Do not rename it as a cleanup.

The plan needs more than adding transactions:

1. Authorize every sensitive action and scope the target record first.
2. Make state checks and related writes atomic under the necessary locks.
3. Use one compatible lock order across callers, model observers, and database
   triggers. Adding locks independently can introduce deadlocks.
4. Treat files, database writes, queue insertion, and external delivery as separate
   failure boundaries. Database rollback cannot restore deleted files.
5. Measure PostgreSQL performance before adding indexes or declaring speed gains.

Evidence levels:

- Source-confirmed: missing action checks, unlocked transitions, separate writes,
  public routes/storage, title-only import matching, cache lifetime, and Docker
  configuration problems.
- Concurrency mechanisms traced in source: conflicting lock order, cancellation
  versus fulfillment, interaction inserts, and queue-after-commit failure windows.
  Reproduce these on an isolated PostgreSQL database before claiming runtime proof.
- Unverified deployment state: actual schema, applied migrations, database role,
  row-security policies, indexes, storage mounts, and query execution plans.

Important boundaries:

- Disabling by soft deletion and changing only account status are different paths.
  Test both; do not claim all disabled sessions survive soft deletion.
- The fine API is intentionally public in an existing test. Closing its data leak
  changes a contract: find consumers and preserve legitimate integrations through
  explicit authentication, rather than silently breaking them.
- RLS changes require a complete web/worker identity design. Do not remove the
  missing-role allowance before authenticated requests and workers can function.
- New catalog identity rules affect future matching. Do not automatically merge,
  split, or rewrite existing catalog records.
- The configured checkout limit and combined reservation capacity have different
  existing checks. User decision: use one combined loan-and-reservation limit, subtracting holds fulfilled by the current checkout.

## Implementation rules

- Reuse existing policies, `EmployeeRoleService`, `Book::validateCopyState()`,
  `FineService`, and `AuditTrail::transaction()` where appropriate.
- Use action-specific edit/delete permissions. Broad helpers that include view
  permission are not sufficient authorization for a write.
- No new framework or dependency for these fixes. No unrelated redesign.
- Add one focused regression test for each security, state, or failure-path fix.
- Use isolated databases and fake mail/SMS/HTTP delivery for tests. Never run
  migrations, seeders, load tests, or test messages against production.
- Use forward migrations for schema changes; do not rewrite applied migrations.
- No automatic data repair, image publication, deployment, or credential rotation.
  Prepare concrete instructions and flag operational work that remains.

## Application structure and query execution

This is a refactor inside Laravel's existing `app/` directory. It does not mean
moving the server/database into the Flutter mobile app, creating a second backend,
or making the mobile app connect directly to PostgreSQL. Livewire can call these
PHP classes directly; an internal HTTP request or new API layer is unnecessary.

### Responsibilities

| Location | Responsibility | Keep out |
| --- | --- | --- |
| `app/Livewire/` | Form state, input validation, calling application classes, translating results/errors into UI messages and redirects | Main business queries, multi-record writes, transaction/lock management |
| `app/Services/` | Business operations, caller authorization, current-state rules, transaction boundaries, coordinated writes, audit records, scheduling follow-up work | Browser state, toast dispatch, redirects, rendering |
| `app/Queries/` when warranted | Substantial read queries, ownership scope, joins/relationships, search, filtering, stable sorting and pagination | Writes, external delivery, transaction orchestration |
| `app/Models/` | Relationships, casts, useful reusable scopes and existing model invariants | UI behavior and whole-workflow orchestration |
| Controllers, commands and jobs | Adapt their inputs and call the same services/query classes where they perform the same operation | Duplicated rules or a second implementation of a transaction |

`app/Queries/` is a proposed small folder, not a new framework. Introduce a class
for a substantial query that needs a clear home or shared callers. Do not add
generic repository interfaces, a service for every table, or pass-through wrappers
around every Eloquent call. Read helpers can remain in an existing focused service
when that is the smaller coherent option.

### How a read query will work

1. Livewire validates and bounds search/filter/page inputs, then calls a named
   query method with the authenticated actor and those values.
2. The query checks the required read ability and applies ownership/visibility
   scope before optional search or filters. Never trust a browser-supplied account
   or student ID as proof of access.
3. The query selects the required data, eager-loads relationships, groups `OR`
   search conditions, and applies stable ordering and bounded pagination. Include
   deleted catalog relations only for the intended history/circulation views.
4. It returns the existing paginator, collection, or model shape the view needs.
   Livewire renders that result without rebuilding the business query.
5. Ordinary SELECTs do not need a transaction or `lockForUpdate()`. Use a short
   read transaction only if the screen requires a consistent multi-query snapshot
   and the requirement has been demonstrated.

### How a write query will work inside a transaction

The application service owns the transaction for one complete business operation.
The Livewire method does not open a second transaction around the service call.

1. Livewire validates input shape and calls the operation with the authenticated
   actor and explicit inputs. It does not pass arbitrary writable model attributes
   or already-authorized browser state into the service.
2. The service validates its own entry-point inputs and checks the operation's
   ability. Its security must hold for controller, command, job, and test callers,
   even when Livewire validation was not involved. Trusted system jobs use an
   explicit, restricted system operation, not a missing-user authorization bypass.
3. Start `AuditTrail::transaction()` for audited writes, or `DB::transaction()`
   where audit grouping is unnecessary. Reuse the existing wrapper rather than
   introducing another transaction abstraction.
4. Load current records on the transaction's database connection. Scope the target
   to its permitted owner/resource, lock the required rows in the cross-workflow
   order established in Stage 4, and sort multiple IDs. Initial lookup results
   and form values do not replace a locked current-state read.
5. Recheck ownership and mutable rules against current records: account eligibility,
   capacity, active loan/hold, copy condition, pickup deadline, unpaid fine state,
   and any other rule specific to that operation. Acquire additional locks only
   through the agreed order; do not independently choose lock sequences here.
6. Write every related row and required audit record in the same transaction.
   A checkout writes its loan, copy status, applicable reservation fulfillment,
   and interaction consistently. A return writes its return, copy condition/status,
   and fine consistently. A payment writes its payment and fine status together.
7. Persist required database-queue work atomically on that same connection when
   scheduling failure would otherwise strand a committed marker or operation.
   Otherwise use after-commit dispatch with explicit failure/retry handling. Do
   not claim after-commit dispatch guarantees delivery or rollback of a committed
   operation. Do not perform network delivery inside a retryable transaction.
8. Commit on success; throw on failure so related database writes roll back.
   Retry only recognized transient database conflicts with a small attempt limit.
   Ensure callbacks and returned results do not accumulate side effects on retries.
9. After success, perform appropriate file cleanup or other recoverable follow-up
   work. Livewire receives the result, refreshes its display, and shows success.
   A post-commit cleanup failure must not be shown as if database writes rolled back.

The exact lock order is deliberately not hard-coded in this plan: existing
waitlist observers, foreign keys, and copy-count triggers must be included in the
Stage 4 lock map before implementation. Transaction scope is one operation, never
the lifetime of a page or user session.

### Extraction order and shared callers

Names below are provisional. Extend an existing focused class instead of adding
a duplicate; settle names after reading all callers.

| Operation | Application home | Callers to reconcile |
| --- | --- | --- |
| Fine lookup and payment | Read query plus existing `FineService` | Fine API, payment page, student details, jobs/tests |
| Reservation creation/cancellation/extension | Focused reservation service methods; reuse existing approval/waitlist services | Student profile, reservation pages, staff dashboard, OPAC controller, scheduler |
| Checkout and return | Focused circulation service methods | Checkout/return components and their event-driven callers |
| Catalog copy state changes | Existing copy invariant plus focused catalog operation | Full edit form, copy modal, deletion/restoration and lost-book paths |
| Account/profile writes | Focused account operation using existing permission helpers | Student/staff profile, user details, tables, bulk operations |
| Student circulation and waitlist reads | Focused query methods/classes | Student pages, staff views, exports where their query contract is shared |
| Imports, reminders and interaction updates | Existing importer/services/commands/models, changed at the actual persistence boundary | Queue workers, continuation jobs, recommendation and checkout callers |

- [ ] Inventory each extracted operation's callers, return shape, permissions,
  validation, model observers, and transaction behavior before moving it.
- [ ] Extract one operation while fixing its confirmed defect; switch all equivalent
  callers and remove the old implementation. Keep tests green before the next one.
- [ ] Preserve public input/result contracts unless a documented security change
  requires an update. Record consumer changes, especially for the fine API.
- [ ] Test service/query behavior directly and keep a small Livewire integration
  test for validation, delegation, errors, and UI response. Include direct-service
  authorization and rollback tests; UI tests alone are insufficient.
- [ ] Review the changed Livewire methods: substantial business queries and writes
  should have one application owner, with no duplicate query left behind.

Implement extraction alongside Stages 2–8, starting with the vulnerable account and
reservation actions. Implementation status is recorded in the stage checklists and progress log below. Do not do a whole-repository
move before establishing behavior and regression tests.

## Ordered stages

### Stage 1 — Establish a trustworthy test baseline

- [ ] Recheck repository instructions, Git state, dependencies, and current callers.
- [ ] Rerun the selected fine, reservation/waitlist, import, checkout, and return
  tests against the configured in-memory SQLite database.
- [ ] Repair stale fixtures: payment tests need the student/audit context they
  now exercise; the fine lookup fixture needs the current loan columns, including
  `lost_at`. Keep meaningful assertions intact.
- [ ] Identify active-profile tests versus legacy `/profile` tests. Add coverage
  to the actual `StudentDetail`, `LibrarianDetail`, and `UserDetails` paths.
- [ ] Establish an isolated PostgreSQL test target for lock, trigger, RLS, and
  PostgreSQL-specific query checks when available. If unavailable, record that
  limitation and continue independent fixes.

Validation: record exact commands, counts, and pre-existing failures. The previous
audit run had 37 tests: 34 passed, one failed, two errored. This is historical
evidence, not a passing baseline for the current checkout.

### Stage 2 — Close authorization and session gaps

Likely scope: account/detail components, reservation actions, role/status
middleware, provider middleware registration, and their callers/tests.

- [ ] Lock target identifiers where they should not be browser-editable.
- [ ] Authorize ownership or the exact staff ability inside each sensitive action,
  including profile/email/status updates, cancellation, reset links, verification
  toggles, reservation creation, deletion, and restoration.
- [ ] Scope student cancellation to the student's own reservation. A locked public
  property alone does not authorize a method argument.
- [ ] Put reusable authorization and scoped target selection in the application
  operation so direct callers cannot bypass a check left only in Livewire.
- [ ] Enforce active account state on protected requests and Livewire updates;
  preserve legitimate pending-registration/setup routes.
- [ ] Register necessary custom persistent middleware after reviewing every route
  it affects. Recheck action permissions even when initial page access was valid.
- [ ] Remove production HTTP test messaging routes; retain console testing tools.

Validation: a student cannot target another account or reservation; view-only staff
cannot write; revoked permissions and status-only deactivation take effect on the
next action; approved self-service and staff flows still work; guests cannot send
test messages. Do not make live messaging calls.

### Stage 3 — Protect private records and document access

Likely scope: fine API routes/controller/consumers, verification upload, student
document URL accessors, reviewer views, storage configuration, and download routes.

- [ ] Identify legitimate fine API consumers and use existing authentication if
  suitable. Apply student ownership and authorized staff/integration access.
- [ ] Store new verification files privately and serve them through an authorized
  endpoint. Update every reviewer link and preview.
- [ ] Prepare a safe, rerunnable migration procedure for existing public documents,
  with verification before removing old copies. Do not move live files during
  implementation or leave public legacy access as the final state.

Validation: guests and unrelated students cannot fetch fines or documents; an
authorized reviewer can preview/download supported files; legitimate consumers
have a tested authenticated path. Record existing-file migration as an operational
requirement until it is actually performed.

### Stage 4 — Make circulation transitions safe under concurrency

Likely scope: checkout/return, reservation creation/approval/cancellation/extension,
lost-book service, catalog editing/deletion/restoration, waitlist allocation,
`AppServiceProvider` book observer, copy-count trigger, and `AuditTrail` wrapper.

- [ ] Map explicit and implicit locks, then document a compatible lock order for
  the affected operations. Sort IDs when locking multiple records.
- [ ] Extract the affected write operation into a focused service as it is fixed;
  move its full invariant checks and transaction together, then update equivalent
  student, staff, OPAC, and job callers. Keep UI responses in the components.
- [ ] Lock and recheck current state inside each transition transaction. Prevent
  cancellation from overwriting fulfillment and extension from reviving an
  expired/cancelled hold.
- [ ] Lock the physical copy during catalog edits and run the existing copy-state
  guard before updating status. Check every alternative copy-update caller.
- [ ] Coordinate account deletion with checkout using the student lock and a
  fresh active-loan check.
- [ ] Add bounded retries to the existing transaction wrapper where justified;
  forward its attempt count to Laravel. Audit callbacks for retry side effects
  before enabling retries, including arrays captured by reference and file work.
- [ ] Verify waitlist observer work remains part of the correct transaction.

Validation: stale catalog form versus checkout; checkout versus reservation;
cancellation versus fulfillment; extension versus expiration; deletion versus
checkout; duplicate return/payment; simultaneous waitlist allocation. Assert both
final records and copy status. SQLite tests do not prove PostgreSQL locking.

### Stage 5 — Make related writes and file replacement recoverable

Likely scope: account/profile management, verification submission, book cover
replacement, and restore/delete operations.

- [ ] Group related profile/account changes and each account's deletion/restoration
  in one transaction. Preserve intentionally partial bulk-operation behavior and
  report which accounts succeeded or were skipped.
- [ ] Save replacement files first; commit database references and account status
  together; delete old files only after success. Clean new files on failure.
- [ ] Handle failed filesystem writes/deletes explicitly without claiming a failed
  post-commit cleanup rolled back an already committed update.

Validation: inject failures between writes and at file storage/cleanup boundaries.
Verify old usable files and records survive rollback, new orphan files are handled,
and retries do not delete a valid replacement.

### Stage 6 — Correct import identity and rollback behavior

Likely scope: catalog spreadsheet import, MARC import matching where shared,
lookup caches, continuation jobs, and import progress tests.

- [ ] Replace title-only matching with a conservative identity using trustworthy
  identifiers and author/edition context. Keep distinct works separate and
  preserve normal multiple-copy imports.
- [ ] Invalidate cached records created in a rolled-back row, or publish cache
  additions only after successful commit. Keep this local to the existing importer.
- [ ] Check barcode normalization collisions, retry behavior, duplicate processing,
  cancellation, progress totals, and continuation dispatch while changing this flow.

Validation: same title/different authors; same work/multiple copies; distinct
editions; absent ISBN; failed row followed by a valid row sharing its publisher or
author. Include the punctuation-normalized barcode collision case. Do not rewrite
existing catalog identities automatically.

### Stage 7 — Make reminder and interaction persistence reliable

Likely scope: due-reminder command, database queue dispatch, notification/SMS
conversion, `UserHistory`, and recommendation/checkout callers.

- [ ] Persist reminder scheduling state and its database-queue work atomically on
  the same connection. Distinguish scheduled from externally delivered state.
- [ ] Keep external network delivery outside transactions and retryable lock
  callbacks. Check notification retries for repeated SMS side effects.
- [ ] Replace interaction read-then-insert with an atomic operation preserving the
  highest real rating and the intended seeded-data/view-timestamp behavior.

Validation: queue insertion failure leaves the reminder retryable; successful
scheduling is not repeated; simultaneous first-view and borrowing interaction
cannot fail checkout or downgrade the real rating. Use fake transports.

### Stage 8 — Correct historical queries and measure hot paths

Likely scope: student loan/history/fine queries, waitlist eligibility, settings
lookups, pagination, and relevant migrations/tests.

- [ ] Include soft-deleted catalog relations for historical/outstanding circulation
  records and matching searches. Keep public catalog deletion filters intact.
- [ ] Move substantial read queries to focused application query methods/classes,
  preserving actor scope, returned pagination, search behavior, and export parity.
- [ ] Batch waitlist account/relationship/count queries and read settings once per
  operation, while preserving queue order, blocking, capacity, and lost-copy rules.
- [ ] Check search case behavior, stable ordering, page-size bounds, repeated
  eager loading, and configured-limit displays; fix demonstrated inconsistencies.
- [ ] Capture query counts and PostgreSQL `EXPLAIN` plans for representative
  SELECT queries. Add indexes only when the measured query warrants them.

Validation: deleted-copy history remains identifiable/searchable; public catalog
still excludes deleted records; blocked/ineligible waiters do not change priority;
query counts do not grow by several queries per waiter. Do not claim latency
improvements without measurements.

### Stage 9 — Prepare database and deployment hardening

Likely scope: forward RLS migrations and scoped identity handling, Dockerfile,
`.dockerignore`, Compose storage, and deployment documentation.

- [ ] Inspect actual roles and applied policies on an isolated PostgreSQL target.
  Establish scoped web/worker identity before introducing fail-closed RLS policies.
  Verify owner/BYPASSRLS behavior and connection identity cannot leak between users.
- [ ] Add Docker build exclusions for secrets, Git history, private storage, and
  host dependencies. Check clean builds do not rely on excluded local artifacts.
- [ ] Share persistent application storage between web and relevant workers;
  verify permissions, export downloads, uploads, and recreation behavior.
- [ ] Prepare rollout notes: existing-file copy, backups, worker restart order,
  migration compatibility, and rebuild of previously contaminated images.

Validation: isolated role-policy matrix; web-to-worker export round trip; uploads
survive container recreation; image inspection contains no local `.env` or private
uploads. Do not publish images, rotate credentials, or deploy automatically.

### Stage 10 — Final verification and handoff

- [ ] Run focused tests for each changed flow, then the appropriate broader suite.
- [ ] Run PostgreSQL integration cases where available; list every unrun case.
- [ ] Review the final diff for accidental data changes and unrelated edits.
- [ ] Reconcile every audit item below with tests, remaining operational work, or
  a documented reason it was not a defect. Keep unfinished items unchecked.
- [ ] Report changed behavior, exact checks/results, migration/rollout work, and
  remaining risks. No production-ready claim while required checks remain unrun.

## Audit coverage map

`A` refers to the first seven-item audit. `B` refers to the expanded fourteen-item
database/transaction audit. These IDs avoid ambiguity between repeated numbering.

| Item | Finding | Stages |
| --- | --- | --- |
| A1 | Editable account targets and missing action authorization | 2 |
| A2 | Public test messaging routes | 2 |
| A3 | Public fine/borrowing data | 3 |
| A4 | Public verification files | 3, 5 |
| A5 | Secrets/private data in Docker build context | 9 |
| A6 | Unshared and nonpersistent Docker application storage | 9 |
| A7 | Status-only deactivation and existing sessions | 2 |
| B1 | Cancellation without ownership checks | 2, 4 |
| B2 | Catalog edit overwrites circulation state | 4 |
| B3 | Conflicting lock order and missing bounded retry support | 4 |
| B4 | Cancellation/fulfillment race | 4 |
| B5 | Partial account writes and deletion/checkout race | 4, 5 |
| B6 | Files removed before database success | 5 |
| B7 | Title-only import identity | 6 |
| B8 | Import cache survives row rollback | 6 |
| B9 | Reminder marker committed before queue insertion | 7 |
| B10 | Interaction creation race interrupts checkout | 7 |
| B11 | Deleted catalog details missing from student history | 8 |
| B12 | Missing-identity allowance in RLS policy | 9 |
| B13 | Repeated waitlist eligibility queries under locks | 8 |
| B14 | Outdated test fixtures | 1, 10 |

## Progress log

### 2026-11-27 — Planning

- Reviewed both audits and the existing transaction, permission, middleware,
  schema, and test configuration patterns.
- Recorded all 21 findings, their dependencies, and verification requirements.
- Corrected plan assumptions about soft deletion, existing public API contracts,
  RLS rollout, catalog identity, and transaction retry side effects.
- Created this document only. No application fixes or operational migrations run.
- Next: Stage 1. Rerun and repair the test baseline before application fixes.

### 2026-11-27 — Application structure and transaction flow added

- Added the requested direction: Livewire delegates substantial reads and business
  writes to PHP classes within Laravel `app/`.
- Defined read-query execution, service-owned transaction boundaries, authorization,
  locked state rechecks, atomic writes, queue scheduling, rollback, and file cleanup.
- Added the extraction order, shared-caller inventory, and service/UI test split.
- Clarified that this does not move the backend into Flutter or require a new API,
  generic repository layer, or transactions for every read.
- Updated planning only; application implementation has not started.
- Next: Stage 1, followed by incremental extraction alongside the fixes.

For each implementation stage append: files changed; behavior fixed; tests run
and results; outstanding risks; next action. Update checklist boxes only when the
work and its required checks are complete.

### 2026-11-27 — Implementation checkpoint

- Stage 1: repaired fine/audit fixtures, the missing `lost_at` field, and stale
  check-in empty-state assertion. Repaired baseline: 31 tests, 103 assertions,
  all passing. The subsequent account/fine/reservation/circulation run passed
  82 tests and 282 assertions. Later changes still require a fresh run.
- Added `AccountManagement`, `ReservationService`, `CirculationService`,
  `FineLookup`, `StudentCirculation`, and `VerificationDocuments`. Livewire
  delegates the affected writes and substantial circulation reads.
- Implemented private new verification uploads, authorized document reads, and a
  preview-first legacy migration command. No existing user files were moved.
- Removed public messaging test routes; added account-state and persistent
  middleware checks; protected account targets and action authorization.
- Implemented conservative CSV/MARC matching, rollback-cache reset, atomic
  interaction upserts and reminder scheduling, and pure notification serialization
  with a separate queued SMS channel. These need the current regression run.
- Docker changes prepare shared persistent storage, build exclusions, loopback
  database publication and web-only schema/cache initialization. Docker's daemon
  is unavailable, so no image/build/recreation claim has been made.
- A temporary PostgreSQL 18 cluster was created under the system temp directory,
  bound only to loopback, with a separate `pgpc_audit_test` database. The existing
  configured database has not been connected to or changed.
- In progress: new failure-path tests and PostgreSQL concurrency/trigger checks.
- Still outstanding: RLS rollout design/forward migration, measured query plans,
  full applicable suite, deployment notes and final diff review.


### 2026-11-27 — Final implementation and verification checkpoint

The scoped code changes are applied. This is not a production deployment or a
claim that the entire repository suite passes. The two Stage 9 boxes remain open
because their required container checks could not run; their source changes are
implemented. No existing production files, environment variables, database rows,
or credentials were changed.

- **Stage 1:** repaired the affected fine, audit, reminder, catalog, profile, and
  circulation fixtures. Replaced the unused Breeze `/profile` tests with tests of
  the actual student profile component. Added denial coverage for librarian and
  general account detail components. SQLite is forced to `:memory:`; test HTTP
  clients reject stray requests.
- **Stages 2–3:** shared account authorization, locked target properties, active
  session middleware, fine ownership/staff scoping, private verification uploads
  and authorized document reads are implemented. Public messaging test routes are
  removed. The legacy document command was exercised only on fake storage.
- **Stage 4:** checkout, returns and reservations use shared application services.
  Title locks precede student locks, then sorted copies, then loan/reservation
  rows. Catalog editing, copy condition/location changes, deletion/restoration,
  CSV/MARC copy creation and expiry were reviewed for the same order. The new
  `CatalogCopyService` shares copy locking/restoration across catalog callers.
  The available-copy observer allocates after commit; scheduler allocation can
  retry independently. The transaction wrapper now forwards a bounded attempts
  count; callbacks with files or side effects retain the default single attempt.
- **Stage 5:** profile/account writes are atomic; verification status and private
  file references commit together. Replacement photos/covers are saved before
  database writes, old files are removed after success, and cleanup failures are
  reported. Injected profile and verification failures preserve original data;
  stale-copy edits and deletion with active loans are rejected.
- **Stage 6:** CSV identity uses author and identifier/edition/year/call-number
  context; MARC no longer falls back to title alone for unidentified books.
  Row rollback discards cached IDs. Tests cover multiple copies, different
  authors/editions without ISBN, normalized barcode collision rollback,
  continuation/progress and MARC periodical issues.
- **Stage 7:** reminder marker and database queue inserts share a transaction.
  Injected queue insertion failure rolls both back; retry succeeds and a later
  rerun adds no jobs. Alert serialization is pure; SMS has its own queued channel.
  Interaction upsert preserves the highest real rating and view timestamps.
  External delivery may still be repeated after an ambiguous transport failure;
  this implementation does not claim exactly-once SMS/email delivery.
- **Stage 8:** `AccountProfiles`, `StudentCirculation` and `FineLookup` own the
  extracted reads. Historical catalog relations include deleted records while
  public catalog filters remain intact. Student history has bounded searches and
  stable cursor ordering. A 3-versus-30 waiter test passed its query-count bound.
  The synthetic PostgreSQL loan plan uses existing `loans_history_cursor_idx`;
  no speculative new index or production latency claim was added.
- **Stage 9:** implemented scoped PostgreSQL identity and the forward RLS migration;
  verified missing identity denial and scope restoration using non-owner
  `web_app_user`. Container source changes add secret/build exclusions, shared
  storage, loopback database publication, and web-only schema initialization.
  Compose syntax passes. Docker daemon unavailable: no image build/inspection,
  web-to-worker export round trip, permissions or recreation test was performed.
- **Stage 10:** reviewed the final diff, ran affected tests, recorded PostgreSQL
  evidence and wrote `backend-remediation-rollout.md`. Runtime deployment and
  existing document/storage migration remain operator work.

#### Recorded checks

- Final combined affected run: **149 tests passed, 610 assertions**. Includes
  account security, data integrity, real profile flows, fine access/payments,
  catalog edits/deletion, all circulation tests, waitlists, recommendations,
  import progress, periodicals and deletion visibility.
- Additional latest account authorization run: **7 tests passed, 17 assertions**.
  These overlap the combined run and must not be added as unique test totals.
- Latest expanded no-ISBN edition/copy regression: **1 test passed, 4 assertions**.
- Disposable PostgreSQL 18.4: **16 checks passed**: same-copy checkout, student
  capacity, cancellation/fulfillment, copy-count trigger, missing-identity RLS,
  student scoping, successful/failed system scope restoration, request scope
  restoration, interaction upsert, checkout/reservation, deletion/checkout,
  duplicate return, duplicate payment, simultaneous allocation and expired-hold
  extension. The temporary server was stopped after testing.
- PHP syntax: **503 files, zero errors**; `git diff --check` clean;
  `docker compose config --no-interpolate --quiet` passed.
- Earlier broad run: **311 tests; 260 passed; 26 failures; 25 errors; 1,129
  assertions**. It preceded final fixture/profile corrections. The entire suite
  was not rerun after those corrections; the final affected set above passed.
  Unresolved areas in that broad run include legacy auth components/routes,
  CAPTCHA setup, seeded login/email/accession collisions, analytics fixtures,
  email-content assertions, enrichment setup and deadline text. Do not label
  every broad-run failure pre-existing without a separate baseline comparison.
- Evidence: `docs/verification/backend-test-results.json` records the check
  summaries and broad-run failing test names; `backend-loan-query-plan.json`
  records the synthetic plan. Neither contains production data.

#### Reproduce focused validation

Use PHP 8.4 with `-d memory_limit=512M` (spreadsheet memory checks can reject an
already-large test process at the default 128 MB). Set `VIEW_COMPILED_PATH` to a
temporary directory and `LOG_CHANNEL=null`, then run:

```text
php -d memory_limit=512M vendor/phpunit/phpunit/phpunit --do-not-cache-result tests/Feature/AccountActionSecurityTest.php tests/Feature/BackendDataIntegrityTest.php tests/Feature/ProfileTest.php tests/Feature/PublicFineLookupTest.php tests/Feature/FinePaymentTest.php tests/Feature/CatalogDeletionServiceTest.php tests/Feature/EditBookOpenLibraryTest.php tests/Feature/SystemModuleWorkflowTest.php tests/Feature/Circulation tests/Feature/ReservationWaitlistTest.php tests/Feature/PersonalRecommendationsTest.php tests/Feature/CatalogImportProgressTest.php tests/Feature/PeriodicalIssueTest.php tests/Feature/CatalogDeletionVisibilityTest.php
```

For PostgreSQL, create a fresh **temporary** cluster as described in the rollout
notes. `tests/Postgres/run.php` refuses the configured application database and
requires the explicit temporary cluster directory and loopback port. Do not run
migrations or concurrency fixtures against the application's configured database.

#### Remaining verification and rollout work

- [x] Repair/triage broad-suite failures: full suite passes 337 tests / 1,420 assertions on 2026-11-28 (latest checkpoint below).
- [ ] Run a clean Docker build and inspect its contents; verify shared-storage
  permissions, exports and upload survival through container recreation.
- [ ] Exercise browser/session behavior using the real deployment runtime role.
- [ ] Extend fault injection to every cover/profile photo storage/delete boundary;
  current injected file rollback coverage is strongest for verification documents.
- [ ] Run a PostgreSQL stale catalog form/checkout interleaving and simultaneous
  first-view/borrow upsert test; current stale form coverage is SQLite and the
  PostgreSQL interaction check verifies sequential conflict-safe upserts.
- [ ] Operator: backup/restore rehearsal, storage copy, legacy document preview/apply,
  runtime role/grants review, coordinated migration/worker restart, smoke checks.

#### Audit reconciliation

| Item | Implemented behavior / evidence | Open operational dependency |
| --- | --- | --- |
| A1 | Shared account action authorization; locked targets; security/profile tests | Deployment smoke check |
| A2 | HTTP test messaging routes removed; 404 tests | Install new routes |
| A3 | Authenticated fine API and ownership/staff query scope; API tests | Review any external consumer |
| A4 | Private uploads, authorized reads, fake-storage migration tests | Migrate legacy files and install web-server deny rule |
| A5 | Docker context excludes secrets/private artifacts; Compose parses | Clean build and image inspection |
| A6 | Shared app storage wired to web/queues/scheduler | Copy existing files and verify recreation/export access |
| A7 | Disabled status/profile/session checks; session revocation test | Runtime smoke check |
| B1 | Owned/staff cancellation in shared service; denial tests | None beyond deployment |
| B2 | Locked current copy-state guard; stale editor test | Additional PostgreSQL stale-form interleaving |
| B3 | Compatible title/student/copy order; concurrency matrix | Deployment monitoring |
| B4 | Locked cancellation/fulfillment; PostgreSQL race check | None beyond deployment |
| B5 | Atomic profile/lifecycle writes; rollback and deletion/checkout tests | None beyond deployment |
| B6 | Replacement-before-write and cleanup-after-commit | Wider photo/cover fault injection |
| B7 | Conservative work identity; author/edition/copy tests | No automatic rewrite of existing catalog identities |
| B8 | Cache discarded on rollback; normalized-barcode collision test | None beyond deployment |
| B9 | Marker and queue insert atomic; failure/retry/idempotent scheduling tests | Same database connection required |
| B10 | Atomic highest-rating upsert; PostgreSQL conflict semantics verified | Additional concurrent first-view/borrow test |
| B11 | Deleted catalog relationships preserved; scoped historical search test | None beyond deployment |
| B12 | Forward fail-closed policies; non-owner role and scope tests | Runtime role/grants and coordinated migration rollout |
| B13 | Batched eligibility queries; waiter query-count bound passed | Production representative latency measurement |
| B14 | Affected fixtures corrected and focused set passing | Remaining broad-suite fixture/legacy test backlog |


## Second-pass implementation plan — 2026-11-27

User decisions: keep default account password generation and first-login behavior
unchanged (finding R5 accepted/excluded). Use one combined loan/hold capacity
limit (R10 authorized). Do not rotate deployed credentials or rewrite existing
catalog identities automatically. Earlier stage checks are reopened for
reconciliation; prior test evidence remains historical evidence, not erased.

Status vocabulary: pending; implemented (not yet verified); verified (named tests
passed); deployment pending; accepted/excluded. A stage closes only after its
required checks pass or an explicit operational limitation is recorded.

| Order | Findings | Work and completion evidence | Status |
| --- | --- | --- | --- |
| 1 | R1–R4, R6 | Enforce email verification with a working resend/verification path; authorize applicant and reservation-block writes in shared services; remove client-supplied lookup metadata and restrict cover downloads; revoke other sessions after password changes. Test denial, redirects, fake HTTP and session invalidation. | Verified: full suite, 337 tests / 1,420 assertions |
| 2 | R9, R10 | Put applicant writes under student-before-account locks; apply combined capacity without counting fulfilled holds twice. Test transaction rollback and PostgreSQL races. | Verified: full suite, 337 tests / 1,420 assertions |
| 3 | R11–R15 | Use Manila calendar days for fines; normalize/skip unusable interaction ISBNs; restrict copy states; retain deleted copy relations in lost workflows; classify business errors and hide unexpected SQL details. Test edge cases and rollback. | Verified: full suite, 337 tests / 1,420 assertions |
| 4 | R16–R18 | Atomically schedule invitation work and conditionally transition import status; distinguish publisher context for unidentified publications. Test queue failure, cancellation and matching. | Verified: full suite, 337 tests / 1,420 assertions |
| 5 | R19–R20 | Bound profile reads and export memory, preserve UI/export contracts, and record sensitive field-change names without values. Verify volume limits and audit rows. | Verified: full suite, 337 tests / 1,420 assertions |
| 6 | R7–R8 | Prepare separate migration/runtime credentials and forward grants; prevent predictable credentials on fresh role creation without rewriting applied migrations. Test actual writes under a restricted role. Deployed credential rotation is operator work only. | Verified: PostgreSQL 20 checks; deployment pending |
| 7 | All applicable | Focused and broader regressions, PHP parsing, diff review, PostgreSQL integration, Docker build/storage verification when available; record every unavailable check. | Automated checks passed; Docker/runtime rollout pending |

R1–R20 refer to the latest numbered audit, preserving its numbering. R5 is the
explicit password exception. Production migration, storage/document copy and
credential rotation remain operator actions. Each checkpoint below must name the
changed behavior, test evidence and next remaining action.



## PAUSED checkpoint — 2026-11-27 (Asia/Manila)

User explicitly paused work because of the usage limit. Do not resume implementation
or testing until the user asks. No deployment or production database work occurred.
No second-pass regression tests have run. The prior 149-test result applies to the
previous implementation, not the edits below. Do not call this checkpoint complete.

### Decisions that must persist

- Default account password generation AND first-login behavior stay unchanged.
  R5 is accepted/excluded; do not implement a password-policy change.
- User explicitly selected ONE COMBINED loan-and-reservation limit. Checkout must
  count active loans + remaining active holds + current items, excluding holds
  fulfilled by the current checkout so each is counted once.
- Preserve the earlier working-tree changes. Do not reset or overwrite them.
- Backend root: C:/Others/Capstone-1/pgpc-lib. Mobile wrapper is unchanged.
- No subagents were used or authorized. No live HTTP/mail/SMS calls or production
  migrations are allowed as verification; use isolated databases and fake delivery.

### Second-pass files applied, not verified

- `app/Services/ApplicantReview.php` NEW: shared single/bulk applicant review,
  exact edit permission, sorted Student locks before Account locks, fresh pending
  state checks, approval document requirement, status/profile updates and queued
  approval mail inside one audited transaction.
- `app/Livewire/Pages/Dashboard/UserApprovals.php`: mutation methods delegate to
  ApplicantReview, common UI result handling; per-page bounds in render. Old
  selectedActionIds helper removed. Check removed imports and UI compatibility.
- `app/Services/AccountManagement.php`: new setReservationBlock with edit
  authorization and shared student/account locking.
- `app/Livewire/Pages/Dashboard/StudentDetail.php`: reservation blocking delegates
  to that service; reservation failures expose DomainException messages only,
  otherwise a generic message.
- `app/Http/Middleware/EnsureEmailVerified.php` NEW: enforces actual Account
  verification fields, preserving student setup/contact verification redirects.
- `app/Notifications/VerifyAccountEmail.php` NEW: queued standard verification
  notification on database connection, after commit.
- `app/Models/Account.php`: overrides hasVerifiedEmail, markEmailAsVerified and
  sendEmailVerificationNotification to match custom fields and queued mail.
  Does NOT add MustVerifyEmail interface (avoids introducing duplicate automatic
  registration emails inside the registration transaction).
- `routes/auth.php`: auth-only verification notice and throttled resend POST.
- `resources/views/auth/verify-email.blade.php` NEW: verification/resend/signout view.
- `bootstrap/app.php`: enables authenticated-session checks and aliases verified
  to the new middleware. Confirm alias merging and middleware order in tests.
- `app/Providers/AppServiceProvider.php`: persistent email/session middleware;
  password changes delete target account's database sessions. Current request may
  save its own refreshed session normally. Must test two-session recovery and
  self-change behavior, including session driver/connection configuration.
- `app/Livewire/Forms/OpenLibraryLookup.php`: public lookup accepts ISBN only,
  rejects extra arguments and checks create/update ability; protected
  fillFromIsbn accepts server-internal prefetched metadata; cover URLs restricted
  to HTTPS covers.openlibrary.org:443 without userinfo and redirects disabled;
  work keys constrained to /works/OL<number>W. No external requests were made.
- `app/Livewire/Forms/EditBookForm.php`: mount calls protected fillFromIsbn;
  status normalized to lowercase and validated against allowed values.
- `app/Models/Book.php`: copy-state guard also rejects unknown status values.
- `app/Services/FineService.php`: calendar-day fine calculations use Asia/Manila,
  including payment-date comparisons. Test midnight/UTC boundaries.
- `app/Services/CirculationService.php`: combined capacity check added; borrowing
  interactions now call UserHistory::recordBorrowing.
- `app/Models/UserHistory.php`: recordBorrowing strips ISBN punctuation, skips
  non-10/13-digit metadata, and calls atomic upsert. Check existing history-key
  behavior and make sure invalid imported ISBN cannot abort a valid checkout.
- `app/Services/LostBookService.php`: copy and relevant loan relations include
  soft-deleted catalog records. `ReservationWaitlistService` includes trashed
  parent detail for handleLostReservations. Review all remaining nested relations.
- `app/Http/Controllers/OpacController.php`: DomainException returns HTTP 422;
  unexpected failures are reported and remain generic.
- `app/Livewire/Pages/Reservation/Index.php`: generic unexpected reservation error.
- `app/Jobs/ProcessStudentImport.php`: invitation job insertion moved inside row
  transaction with beforeCommit; guards same database connection; completion
  uses WHERE status=importing. Outer error marks failed row after rollback.
- `app/Livewire/Pages/Dashboard/ImportStudents.php`: invitation retry locks the
  failed row and updates pending + inserts job within one transaction.
- `app/Services/CatalogSpreadsheetImportService.php`: no-ISBN candidates also
  require matching publisher ID.
- `app/Services/ExtractMarcData.php`: no-ISBN candidates also filter publisher
  name. IMPORTANT: current fallback is 'Unknown Publisher'; verify it matches
  the importer's actual publisher default/normalization before retaining it.
- `app/Services/AuditTrail.php`: Student/Librarian and Account sensitive-field
  updates emit profile_changed events containing changed FIELD NAMES only.
  No raw email/phone/password values added. Check handwritten test schemas now
  have required audit tables and verify event writes roll back with services.

### Exact resume point and necessary review

The final attempted tool call was READ ONLY and was interrupted by the user. It
would have read publisher defaults, StudentImportTest, AccountProfiles, profile
views and librarian transaction usage. No tests or implementation from that call
should be assumed to have happened. No migrations or PostgreSQL server started
in this second pass. The earlier disposable PostgreSQL server had been stopped.

1. Read this checkpoint and Git status; inspect the current files before editing.
2. Parse all changed PHP and inspect the diff for syntax/replacement mistakes.
3. Verify MARC publisher fallback and AccountApprovalResultEmail Queueable usage.
   ApplicantReview currently queues required mail in the transaction; add/verify
   same-connection enforcement as used by reminder/student-import scheduling.
4. Check new email middleware notice view/resend flow and auth.session ordering.
   Existing tests for ISBN lookup that ran as guests will need legitimate staff
   authentication now. Preserve intended security instead of weakening guards.
5. Add focused tests for: view-only single/bulk applicant denial; reservation
   blocking denial; approval rollback; revoked email access/resend/signed link;
   password-reset session revocation; malicious prefetched/cover URL denial;
   combined capacity including fulfillment subtraction; Manila fine boundaries;
   invalid imported ISBN; invalid status; deleted-copy lost workflow; OPAC 422;
   invitation enqueue rollback/retry; conditional cancellation; publisher identity;
   sensitive audit names without values. No new tests written yet in this pass.
6. Finish R19: bounded profile queries and export memory while preserving totals,
   histories and UI/export contracts. AccountProfiles currently still loads full
   transaction graphs; inspect all consumers before changing return shapes.
7. Finish R7/R8: separate runtime/migration database credentials, forward grants,
   and safe fresh role provisioning. Do NOT edit already-applied migrations or
   rotate actual deployed credentials automatically. These source changes have
   NOT been made yet in this pass.
8. Run appropriate focused/broader SQLite regressions and PostgreSQL concurrency/
   restricted-role writes. Record exact results and known broader-suite backlog.
9. Reconcile stage checkboxes against evidence, update rollout notes and final
   report. Docker runtime/build/storage checks remain pending if daemon unavailable.

### Test/runtime notes for resumption

- PHP 8.4: C:/Users/Joedel/.config/herd/bin/php84/php.exe.
- Run direct PHPUnit with `-d memory_limit=512M --do-not-cache-result` and forced
  in-memory SQLite from phpunit.xml / Tests\TestCase guard. Avoid composer test
  because its config:clear affects the actual runtime cache.
- Use temporary VIEW_COMPILED_PATH and LOG_CHANNEL=null; tests prevent stray HTTP.
- Earlier sandbox runs could not read vendor/autoload despite file existence;
  isolated test commands previously needed require_escalated approval. Do not
  infer a production database connection is safe as a workaround.
- Escalated temp path is C:/Users/Joedel/AppData/Local/Temp; the sandbox TEMP can
  differ. Prefer explicit paths when reading those test logs.
- Always use Python Path.read_text/write_text with encoding='utf-8'.
- Prior evidence remains under docs/verification; none verifies these new edits.


## Resume — 2026-11-28 (Asia/Manila)

User authorized fixes in **pgpc-lib only**. No Flutter/mobile changes. Default
account password generation and first-login behavior stay unchanged; combined
loan/reservation capacity remains authorized. Fix middleware wiring, remaining
lost/import/queue/history/capacity issues, bounded profile/export reads, and
database deployment separation, then run isolated regressions and record evidence.
Prior passing test results do not verify the paused implementation. Do not deploy
or rotate existing credentials automatically.


### Resumed implementation checkpoint — 2026-11-28

This checkpoint supersedes the paused resume checklist above. Scope remains
`pgpc-lib` only. Default account password generation, imported default passwords,
first-login prompts and skip/reminder behavior are preserved.

- Fixed the overwritten `verified` middleware alias and provided notice, resend,
  signed verification and consistent boolean/timestamp verification behavior.
  Persistent Livewire/session guards apply after password or verification changes.
  The public OPAC action now also rejects an unverified email.
- Applicant review uses edit permission, Student-before-Account locks, current
  pending/document checks and a same-connection database queue insertion inside
  the audited transaction. Queue-failure regression verifies complete rollback.
- Checkout, reservation creation, allocation and both reservation UIs now use the
  configured combined limit. Removed the remaining separate three-hold caps.
  Fulfilled holds count once; checkout UI derives its slots from the shared query.
- Fixed Manila fine-day boundaries, consistent new view/borrow ISBN keys, known
  copy-state validation, deleted-title lost reporting, MARC publisher fallback,
  and expected-versus-unexpected reservation error classification.
- Imported-account creation and invitation insertion share a transaction; queue
  failure leaves no imported account. Existing cancelled-import completion guard
  and invitation retry behavior remain covered by import tests.
- Profile loans, holds, past holds and fines now paginate. Counts and unpaid sums
  use all rows in SQL; recent activity reads six records. Librarian activity uses
  SQL counts. Historical catalog links include soft-deleted records.
- Catalog/student XLSX rows stream from batches of 200 to per-workbook disk-cached
  cells. Cleanup runs on success/failure. A 50,000-total-row bound fails with
  filter guidance and never publishes a truncated workbook. No new dependency.
- Sensitive profile audit events record changed field names without their values.
- Docker runtime identity is fixed to `web_app_user`; an explicit tools-profile
  migration service uses separate owner credentials. Fresh database role
  provisioning runs before historical migrations. Non-Docker migrations also
  refuse missing preprovisioned roles, preventing predictable legacy passwords
  on a fresh install. A forward grant migration covers later/future tables and
  sequences. Existing passwords/roles are not changed automatically.
- Updated stale auth tests to current components/routes/mail, repaired incomplete
  fixtures, and corrected the actual password-confirmation layout and role redirect.

Final verification is recorded below. Earlier partial/broad failures are
superseded by this named full-suite run. Docker build/storage recreation remains
pending because the Docker Desktop Linux daemon is unavailable. No deployment occurred.


### Final verification — 2026-11-28 (Asia/Manila)

- **Full backend suite: 337/337 tests passed, 1,420 assertions.** Forced in-memory
  SQLite; fake/array transports; temporary compiled views. The earlier broad-suite
  failures are resolved by current behavior/fixture corrections. No tests skipped
  or disabled to obtain this result. The two newest OPAC regressions also passed
  separately (2 tests / 7 assertions).
- **Disposable PostgreSQL 18: 20 checks passed**, including concurrent writes under
  `web_app_user`, an actual restricted login performing checkout/return/profile/
  audit/history writes, fail-closed/student RLS, identity restoration and refusal
  of fresh migration without preprovisioned roles. Both temporary servers stopped.
- **524 PHP files parsed**, `git diff --check` passed, Compose syntax passed using
  `--no-interpolate`, both changed shell scripts passed `bash -n`.
- Evidence: `docs/verification/backend-second-pass-test-results.json`,
  `backend-second-pass-postgres-results.json` and
  `backend-second-pass-loan-query-plan.json`. Earlier evidence files remain
  historical records and were not overwritten.
- Default account password generation and first-login/skip/reminder behavior are
  unchanged; import and password-reminder regressions pass. No mobile edits.

**Remaining operator/runtime checks:** clean Docker image build and inspection,
shared-storage recreation/uploads/exports, production-role/ownership review,
backup/restore rehearsal, private legacy-document migration, and deployment
smoke checks. Existing credentials, production database, `.env`, deployed storage
and services were not changed. See `backend-remediation-rollout.md` before rollout.
The earlier optional wider photo/cover fault-injection and additional PostgreSQL
interleaving checks remain unclaimed; these results do not prove every possible
failure or production load pattern.
