<?php

use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use App\Models\ReservationWaitlist;
use App\Models\Student;
use App\Models\UserHistory;
use App\Queries\AuditLogQuery;
use App\Queries\DashboardReadQuery;
use App\Queries\DashboardSummaryQuery;
use App\Queries\StaffReservationQuery;
use App\Services\AccountManagement;
use App\Services\CirculationService;
use App\Services\DatabaseIdentity;
use App\Services\FineService;
use App\Services\ReservationService;
use App\Services\ReservationWaitlistService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;

// Explicitly opt in to a disposable cluster; never use the application's .env database.
$cluster = getenv('PGPC_PG_TEST_ROOT');
$port = getenv('PGPC_PG_TEST_PORT');
if (! $cluster || ! preg_match('/^pgpc-audit-[a-f0-9]{32}$/', basename($cluster))
    || ! is_file($cluster.'/data/postmaster.pid') || ! ctype_digit((string) $port)) {
    fwrite(STDERR, "Provide PGPC_PG_TEST_ROOT and PGPC_PG_TEST_PORT for a disposable audit cluster.\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
$settings = ['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $cluster.'/no-cached-config.php',
    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port,
    'DB_DATABASE' => 'pgpc_audit_test', 'DB_USERNAME' => 'pgpc_audit_admin', 'DB_PASSWORD' => '', 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'database',
    'MAIL_MAILER' => 'array', 'SCOUT_DRIVER' => 'collection', 'TELESCOPE_ENABLED' => 'false',
    'LOG_CHANNEL' => 'null', 'BCRYPT_ROUNDS' => '4', 'VIEW_COMPILED_PATH' => $cluster.'/views'];
foreach ($settings as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$actual = DB::selectOne('SELECT current_database() AS name, inet_server_port() AS port, current_setting(\'data_directory\') AS directory');
$expected = str_replace('\\', '/', realpath($cluster.'/data'));
if ($actual->name !== 'pgpc_audit_test' || (int) $actual->port !== (int) $port
    || strcasecmp(str_replace('\\', '/', $actual->directory), $expected) !== 0) {
    throw new RuntimeException('Refusing to test a database outside the disposable cluster.');
}
Notification::fake();
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Mail::fake();

if (($argv[1] ?? '') === 'worker') {
    DB::statement('SET ROLE web_app_user');
    $input = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    config(['settings.library_config.max_loan_limit' => $input['limit'] ?? 3]);
    $actor = Account::findOrFail($input['actor']);
    touch($input['ready']);
    $deadline = microtime(true) + 20;
    while (! is_file($input['go'])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Concurrency barrier timed out.');
        }
        usleep(20000);
    }
    try {
        if ($input['operation'] === 'cancel') {
            app(ReservationService::class)->cancel($actor, $input['reservation']);
        } elseif ($input['operation'] === 'reserve') {
            app(ReservationService::class)->create($actor, $input['student'], $input['detail'], $input['book'], now('Asia/Manila')->addDay()->toDateString());
        } elseif ($input['operation'] === 'delete-account') {
            app(AccountManagement::class)->delete($actor, $input['target']);
        } elseif ($input['operation'] === 'return') {
            app(CirculationService::class)->returnBooks($actor, $input['student'], [$input['loan']], [$input['loan'] => 2], []);
        } elseif ($input['operation'] === 'allocate') {
            app(ReservationWaitlistService::class)->allocate($input['detail']);
        } elseif ($input['operation'] === 'extend') {
            app(ReservationService::class)->extend($actor, $input['reservation']);
        } elseif ($input['operation'] === 'expire') {
            app(ReservationWaitlistService::class)->expireReservations();
        } elseif ($input['operation'] === 'payment') {
            app(FineService::class)->confirmPayment($input['fine'], $input['student'], $actor);
        } else {
            app(CirculationService::class)->checkout($actor, $input['student'], [['book_id' => $input['book'], 'reservation_id' => $input['reservation'] ?? null]], 'take_home', now('Asia/Manila')->addDay()->toDateString());
        }
        echo json_encode(['result' => 'ok']), PHP_EOL;
    } catch (DomainException|ModelNotFoundException $e) {
        echo json_encode(['result' => 'rejected', 'message' => $e->getMessage()]), PHP_EOL;
    }
    exit;
}

try {
    Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
    throw new RuntimeException('Fresh migrations must refuse missing preprovisioned roles.');
} catch (LogicException $e) {
    check(str_contains($e->getMessage(), 'Provision web_app_user'), 'Unexpected migration preflight failure.');
}
check(! DB::selectOne("SELECT count(*) AS total FROM pg_roles WHERE rolname IN ('web_app_user', 'db_admin_user')")->total, 'Migration installed predictable legacy role credentials.');
// Match fresh deployment provisioning before the historical role migration.
DB::statement('CREATE ROLE web_app_user LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS');
DB::statement('CREATE ROLE db_admin_user NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS');
if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
foreach ([
    'roles' => [['id' => 1, 'name' => 'Admin'], ['id' => 4, 'name' => 'Student']],
    'account_statuses' => [['id' => 1, 'status_name' => 'Active']],
    'library_statuses' => [['id' => 1, 'status' => 'Active']],
    'book_conditions' => [['id' => 2, 'status' => 'Good']],
    'reservation_statuses' => [['id' => 1, 'status' => 'Pending'], ['id' => 2, 'status' => 'Approved'], ['id' => 3, 'status' => 'Fulfilled'], ['id' => 4, 'status' => 'Cancelled'], ['id' => 5, 'status' => 'Expired']],
    'languages' => [['id' => 1, 'lang' => 'English']],
    'book_types' => [['id' => 1, 'type' => 'Book']],
    'publishers' => [['id' => 1, 'name' => 'Test Publisher']],
    'borrow_types' => [['id' => 1, 'name' => 'Regular Check-out']],
] as $table => $rows) {
    DB::table($table)->insertOrIgnore($rows);
}
// Explicit IDs above must not leave PostgreSQL's sequences behind the fixture data.
foreach (['roles', 'account_statuses', 'library_statuses', 'book_conditions', 'reservation_statuses', 'languages', 'book_types', 'publishers', 'borrow_types'] as $table) {
    DB::statement("SELECT setval(pg_get_serial_sequence('$table', 'id'), (SELECT max(id) FROM $table))");
}
function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function account(bool $staff = false): Account
{
    $id = bin2hex(random_bytes(6));
    $account = Account::create(['role_id' => $staff ? 1 : 4, 'status_id' => 1, 'username' => $id, 'email' => $id.'@example.test', 'password_hash' => 'test-password']);
    if ($staff) {
        $account->librarian()->create(['school_id_number' => $id, 'first_name' => 'Staff', 'last_name' => 'Test']);
    } else {
        $account->student()->create(['school_id_number' => $id, 'first_name' => 'Student', 'last_name' => 'Test', 'library_status_id' => 1]);
    }

    return $account;
}
function copyForTest(string $status = 'available'): Book
{
    $data = BookData::create(['book_title' => 'Concurrency '.bin2hex(random_bytes(5)), 'language_id' => 1]);
    $detail = BookDetail::create(['book_data_id' => $data->id, 'format' => 'Book', 'call_number' => 'TEST', 'book_type_id' => 1, 'publisher_id' => 1]);

    return Book::create(['book_detail_id' => $detail->id, 'book_condition_id' => 2, 'accession_number' => bin2hex(random_bytes(8)), 'status' => $status]);
}
function parallel(array $inputs): array
{
    global $cluster;
    $go = $cluster.'/go-'.bin2hex(random_bytes(4));
    $processes = [];
    foreach ($inputs as $index => $input) {
        $input += ['ready' => $go.'-'.$index, 'go' => $go];
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', __FILE__, 'worker', json_encode($input)], dirname(__DIR__, 2));
        $process->setTimeout(45)->start();
        $processes[] = [$process, $input['ready']];
    }
    $deadline = microtime(true) + 30;
    foreach ($processes as [$process, $ready]) {
        while (! is_file($ready)) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException('Worker failed before barrier: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(20000);
        }
    }
    touch($go);
    $results = [];
    foreach ($processes as [$process]) {
        $process->wait();
        check($process->isSuccessful(), 'Worker error: '.$process->getErrorOutput().$process->getOutput());
        $results[] = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    }

    return $results;
}

$staff = account(true);
$one = account();
$two = account();
$book = copyForTest();
$result = parallel([
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $one->student->id, 'book' => $book->id],
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $two->student->id, 'book' => $book->id],
]);
check(count(array_filter($result, fn ($r) => $r['result'] === 'ok')) === 1, 'Exactly one checkout must succeed.');
check(BorrowingTransaction::where('book_id', $book->id)->whereNull('return_date')->count() === 1, 'Duplicate active loan.');
check($book->fresh()->status === 'borrowed' && $book->fresh()->bookDetail->available_copies === 0, 'Copy status/count trigger mismatch.');

$student = account();
$first = copyForTest();
$second = copyForTest();
$result = parallel([
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $student->student->id, 'book' => $first->id, 'limit' => 1],
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $student->student->id, 'book' => $second->id, 'limit' => 1],
]);
check(count(array_filter($result, fn ($r) => $r['result'] === 'ok')) === 1, 'Concurrent checkouts exceeded the student limit.');

$owner = account();
$reserved = copyForTest('reserved');
$reservation = BookReservation::create(['book_id' => $reserved->id, 'student_id' => $owner->student->id, 'account_id' => $owner->id,
    'reservation_status_id' => 2, 'reservation_date' => now(), 'due_date' => now()->addDay()]);
parallel([
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $owner->student->id, 'book' => $reserved->id, 'reservation' => $reservation->id],
    ['operation' => 'cancel', 'actor' => $owner->id, 'reservation' => $reservation->id],
]);
$status = (int) $reservation->fresh()->reservation_status_id;
check(($status === 3 && $reserved->fresh()->status === 'borrowed') || ($status === 4 && $reserved->fresh()->status === 'available'), 'Cancellation corrupted fulfillment.');

// Competing reservation and checkout share the title/copy locks.
$borrower = account();
$reserver = account();
$contested = copyForTest();
parallel([
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $borrower->student->id, 'book' => $contested->id],
    ['operation' => 'reserve', 'actor' => $reserver->id, 'student' => $reserver->student->id, 'book' => $contested->id, 'detail' => $contested->book_detail_id],
]);
$activeLoan = BorrowingTransaction::where('book_id', $contested->id)->whereNull('return_date')->count();
$hold = BookReservation::where('book_id', $contested->id)->whereIn('reservation_status_id', [1, 2])->count();
check($activeLoan + $hold === 1 && $contested->fresh()->status === ($activeLoan ? 'borrowed' : 'reserved'), 'Checkout/reservation conflict.');

$deletable = account();
$deleteCopy = copyForTest();
parallel([
    ['operation' => 'checkout', 'actor' => $staff->id, 'student' => $deletable->student->id, 'book' => $deleteCopy->id],
    ['operation' => 'delete-account', 'actor' => $staff->id, 'target' => $deletable->id],
]);
$deleted = Account::withTrashed()->findOrFail($deletable->id)->trashed();
$issued = BorrowingTransaction::where('book_id', $deleteCopy->id)->whereNull('return_date')->exists();
check($deleted !== $issued && $deleteCopy->fresh()->status === ($issued ? 'borrowed' : 'available'), 'Deletion and checkout left an inactive borrower with a new loan.');

$loan = BorrowingTransaction::where('book_id', $book->id)->whereNull('return_date')->firstOrFail();
$result = parallel(array_fill(0, 2, ['operation' => 'return', 'actor' => $staff->id, 'student' => $loan->school_id, 'loan' => $loan->id]));
check(count(array_filter($result, fn ($r) => $r['result'] === 'ok')) === 1 && $loan->fresh()->return_date !== null && $book->fresh()->status === 'available', 'Duplicate return was accepted.');

$waiter = account();
$waitingCopy = copyForTest('borrowed');
ReservationWaitlist::create(['book_detail_id' => $waitingCopy->book_detail_id, 'student_id' => $waiter->student->id, 'account_id' => $waiter->id]);
DB::table('books')->where('id', $waitingCopy->id)->update(['status' => 'available']);
parallel(array_fill(0, 2, ['operation' => 'allocate', 'actor' => $staff->id, 'detail' => $waitingCopy->book_detail_id]));
check(BookReservation::where('book_id', $waitingCopy->id)->whereIn('reservation_status_id', [1, 2])->count() === 1 && $waitingCopy->fresh()->status === 'reserved', 'Concurrent allocation duplicated a hold.');

$expiredOwner = account();
$expiredCopy = copyForTest('reserved');
$expiredHold = BookReservation::create(['book_id' => $expiredCopy->id, 'student_id' => $expiredOwner->student->id, 'account_id' => $expiredOwner->id,
    'reservation_status_id' => 2, 'reservation_date' => now()->subDays(2), 'due_date' => now()->subMinute()]);
parallel([
    ['operation' => 'extend', 'actor' => $staff->id, 'reservation' => $expiredHold->id],
    ['operation' => 'expire', 'actor' => $staff->id],
]);
check((int) $expiredHold->fresh()->reservation_status_id === 5 && $expiredCopy->fresh()->status === 'available', 'An expired hold was revived by extension.');

DB::table('fine_types')->insertOrIgnore(['id' => 1, 'name' => 'Overdue']);
$fine = Fine::create(['student_id' => $loan->school_id, 'borrowing_transaction_id' => $loan->id, 'fine_type_id' => 1, 'amount' => 10, 'fine_status' => 'unpaid']);
$result = parallel(array_fill(0, 2, ['operation' => 'payment', 'actor' => $staff->id, 'student' => $loan->school_id, 'fine' => $fine->id]));
check(count(array_filter($result, fn ($r) => $r['result'] === 'ok')) === 1 && $fine->fresh()->fine_status === 'paid' && $fine->payments()->count() === 1, 'Duplicate payment was recorded.');

DB::statement('SET ROLE web_app_user');
DB::selectOne("SELECT set_config('app.current_user_role', '', false), set_config('app.current_student_id', '', false)");
check(BorrowingTransaction::count() === 0, 'Missing database identity must deny loan reads.');
DatabaseIdentity::forActor($one, function () use ($one) {
    check(! BorrowingTransaction::where('school_id', '!=', $one->student->id)->exists(), 'Student identity leaked another borrower.');
    DatabaseIdentity::system(fn () => check(BorrowingTransaction::count() >= 2, 'Trusted worker scope cannot inspect allocation capacity.'));
    check(! BorrowingTransaction::where('school_id', '!=', $one->student->id)->exists(), 'System scope leaked into student scope.');
    try {
        DatabaseIdentity::system(fn () => DB::statement('SELECT pgpc_deliberately_missing_function()'));
        throw new RuntimeException('Expected an injected PostgreSQL error.');
    } catch (QueryException $e) {
        check(! BorrowingTransaction::where('school_id', '!=', $one->student->id)->exists(), 'Failed system scope leaked its identity.');
    }

});
check(BorrowingTransaction::count() === 0, 'Request identity leaked after completion.');
DB::statement('RESET ROLE');
DB::selectOne("SELECT set_config('app.current_user_role', 'system', false)");
UserHistory::upsertHighestRating($one->id, '1111111111', 2);
UserHistory::upsertHighestRating($one->id, '1111111111', 1);
check(UserHistory::where('user_id', $one->id)->where('isbn', '1111111111')->value('rating') === 2, 'Interaction upsert downgraded a real borrowing.');
check(UserHistory::where('user_id', $one->id)->where('isbn', '1111111111')->value('last_viewed_at') !== null, 'View timestamp was not preserved.');
$runtimeStudent = account();
$runtimeCopy = copyForTest();
config(['database.connections.pgsql_runtime_test' => array_merge(config('database.connections.pgsql'), ['username' => 'web_app_user'])]);
$ownerConnection = DB::getDefaultConnection();
DB::setDefaultConnection('pgsql_runtime_test');
try {
    $identity = DB::selectOne('SELECT session_user AS name, current_user AS role');
    check($identity->name === 'web_app_user' && $identity->role === 'web_app_user', 'Test did not log in as the restricted runtime role.');
    $auditPrivileges = DB::selectOne("SELECT has_table_privilege(current_user, 'audit_logs', 'UPDATE') AS can_update, has_table_privilege(current_user, 'audit_logs', 'DELETE') AS can_delete, has_table_privilege(current_user, 'audit_logs', 'TRUNCATE') AS can_truncate");
    check(! $auditPrivileges->can_update && ! $auditPrivileges->can_delete && ! $auditPrivileges->can_truncate, 'Runtime audit records are mutable.');
    check(DB::selectOne("SELECT current_setting('app.current_user_role', true) AS role")->role === 'guest', 'An unscoped runtime connection must start as a guest.');
    config(['settings.library_config.max_loan_limit' => 3]);
    DatabaseIdentity::forActor($staff, function () use ($staff, $runtimeStudent, $runtimeCopy) {
        app(CirculationService::class)->checkout($staff, $runtimeStudent->student->id, [['book_id' => $runtimeCopy->id]], 'take_home', now('Asia/Manila')->addDay()->toDateString());
        $loan = BorrowingTransaction::where('book_id', $runtimeCopy->id)->firstOrFail();
        app(CirculationService::class)->returnBooks($staff, $runtimeStudent->student->id, [$loan->id], [$loan->id => 2], []);
        check($loan->fresh()->return_date !== null, 'Runtime role could not complete a return.');
        app(AccountManagement::class)->updateProfile($staff, $runtimeStudent->id, ['first_name' => 'Updated runtime', 'last_name' => 'Student', 'email' => $runtimeStudent->email]);
        UserHistory::upsertHighestRating($runtimeStudent->id, '9780140328721', 2);
        check(DB::table('audit_logs')->exists(), 'Runtime role could not write audit records.');
        check(DB::table('jobs')->count() >= 0, 'Runtime role cannot access later queue tables.');
        $summary = app(DashboardSummaryQuery::class)->forActor($staff);
        check($summary['copies'] === Book::count(), 'PostgreSQL dashboard copy count diverged.');
        $dashboard = (new DashboardReadQuery($staff))->data();
        check($dashboard['canViewCirculation'], 'PostgreSQL dashboard read failed.');
        (new StaffReservationQuery($staff, ['search' => '1', 'timeFilter' => 'today']))->reservations();
        (new AuditLogQuery($staff, ['category' => 'business', 'outcome' => 'success']))->data();
        $marc = app(App\Services\ExtractMarcData::class)->importRecords($staff, [['title'=>'Runtime MARC fixture']], ['accession_prefix'=>'RUNTIME-MARC-']);
        check($marc['imported_count'] === 1, 'Runtime role could not import an authorized MARC record.');
        $import = App\Models\StudentImport::create(['uploaded_by'=>$staff->id,'filename'=>'cancelled.csv','status'=>'reviewed']);
        $import->rows()->create(['row_number'=>1,'data'=>['school_id_number'=>'NEVER-IMPORTED','first_name'=>'Cancelled','last_name'=>'Fixture','email'=>null],'status'=>'pending']);
        app(App\Services\StudentImportActions::class)->start($staff, $import->id);
        app(App\Services\StudentImportActions::class)->cancel($staff, $import->id);
        app(App\Services\StudentImportProcessor::class)->process($import->id);
        check($import->fresh()->status === 'cancelled' && $import->rows()->where('status','pending')->count() === 1
            && ! Student::where('school_id_number','NEVER-IMPORTED')->exists(), 'Cancelled runtime import processed a row.');
    });
    DatabaseIdentity::forActor($runtimeStudent, function () use ($runtimeStudent) {
        check(! BorrowingTransaction::where('school_id', '!=', $runtimeStudent->student->id)->exists(), 'Real runtime login leaked another student loan.');
    });
} finally {
    DB::setDefaultConnection($ownerConnection);
    DB::purge('pgsql_runtime_test');
}
DB::insert("INSERT INTO borrowing_transactions (school_id, book_id, issued_by_id, borrow_type_id, issued_condition_id, issued_date, due_date, return_date, created_at, updated_at) SELECT ?, ?, ?, 1, 2, CURRENT_TIMESTAMP - INTERVAL '10 days', CURRENT_TIMESTAMP - INTERVAL '3 days', CURRENT_TIMESTAMP - INTERVAL '2 days', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM generate_series(1, 1000)", [$one->student->id, $book->id, $staff->librarian->id]);
DB::statement('ANALYZE borrowing_transactions');
$plan = DB::select('EXPLAIN (FORMAT JSON) SELECT id FROM borrowing_transactions WHERE school_id = ? AND return_date IS NULL AND lost_at IS NULL ORDER BY due_date, id LIMIT 10', [$one->student->id]);
file_put_contents($cluster.'/loan-query-plan.json', json_encode($plan, JSON_PRETTY_PRINT));
echo json_encode(['result' => 'passed', 'checks' => ['single-copy checkout', 'student capacity', 'cancellation versus fulfillment', 'copy-count trigger', 'fail-closed RLS', 'student identity scope', 'system scope restoration', 'request identity restoration', 'failed system scope restoration', 'atomic interaction upsert', 'checkout versus reservation', 'account deletion versus checkout', 'duplicate return', 'simultaneous waitlist allocation', 'extension versus expiration', 'duplicate payment', 'restricted role concurrency writes', 'actual runtime login checkout and return', 'runtime audit and interaction writes', 'fresh migration requires secure role provisioning'], 'query_plan' => $cluster.'/loan-query-plan.json']), PHP_EOL;
