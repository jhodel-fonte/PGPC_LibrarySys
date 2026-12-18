# Backend extraction contracts

## Ownership

Livewire owns browser state, format validation, and presentation. Completed reads
belong to query classes; business writes belong to authorized application
services. Queries may compose builders internally, but do not expose them to
Livewire. Export iterators are consumed inside the worker's actor/database scope.
Payment lists use bounded pages named `payment_loans` and `payment_fines`;
selecting a fine remains independent of the visible page. Existing cursor and
profile paginator names are preserved.

## Count definitions

- Dashboard total books: non-deleted physical `books` rows, including equipment;
  this preserves the existing metric, not a distinct bibliographic-title count.
- Total students: non-deleted `students` rows. Staff student tables separately
  require a non-deleted account and profile and retain their existing role scope.
- Catalog titles: visible non-deleted `book_details` with visible bibliographic
  data and at least one visible copy, filtered by the selected catalog kind.
- Active loans: no return date and no lost-report date. Overdue additionally
  requires a due timestamp before now. Unresolved lost cases remain separate.
- Pending reservations: status 1. Active holds: statuses 1 and 2.
- Dashboard category distribution assigns a loan to its title's lowest category
  ID, or Uncategorized. Multiple category tags never duplicate a loan's total.
- Daily/monthly dashboard ranges are half-open Manila calendar boundaries
  converted to the application's database timestamp timezone.
- Counts are read from the database. No shared JSON summary or summary cache is
  introduced. They never authorize checkout, reservation, return, or payment.

## Existing lock dependencies

Keep these dependencies while extracting; an extraction is not permission to
introduce a new lock order.

| Workflow | Explicit coordination |
| --- | --- |
| Checkout / return | Sorted catalog-detail rows, student, sorted copies, dependent loan/reservation rows |
| Reservation create / cancel / extend / approve | Catalog detail, student, copy, reservation |
| Catalog copy edit / restore / deletion | Catalog detail before copies; copy guards inspect active circulation |
| Account deletion / restoration / profile change | Student before account; checkout shares the student lock |
| Waitlist allocation / lost-case handling | Catalog detail, sorted affected students; existing allocator coordinates waitlist entries, copies, and reservations under the title lock |
| Fine payment | Fine row before payment insertion and fine-state change |
| Import row | Import header before staged row, then the existing catalog/account workflow |
| Waitlist join / contact and password updates | Catalog detail first for waitlist joins, then student before account; account security updates share the lifecycle student/account order |

The copy-count database trigger writes the parent detail row, which is why copy
work starts with catalog details. The book observer allocates after commit;
do not move its allocation back into an unrelated caller's transaction. Audit
insertion is in the business transaction. Queue insertion is atomic only when
using the same connection and a database queue before commit.

Do not add independent account-first or copy-first lock helpers. Verify changed
workflows with the disposable PostgreSQL harness, including runtime-role RLS.
SQLite verifies behavior and rollback, not row-lock concurrency.

## Failure boundaries

Prepare a new cover once outside retryable transaction callbacks. Keep the old
file through commit; clean the new file only after final failure. Cleanup or
delivery failure does not undo committed data. Never perform network delivery
inside retryable callbacks.

Required successful business audit records commit with the operation. Failure
and denial records are written after the owning transaction has unwound; on a
database outage report safe metadata to application logging. Never log secrets,
raw requests, or private target data merely to describe a denial. Restore actor,
database, and audit-group context in finally blocks, including queue workers.

## Verification and rollout

Use isolated in-memory PHPUnit databases, fake transports, and a disposable
PostgreSQL cluster. Apply forward migrations using the migration owner, then
restart workers. Verify audit-table runtime restrictions after broad grants.
Production deployment, legacy-file migration, sequence repair, and retention
changes are operator tasks, not automatic actions in this refactor.
