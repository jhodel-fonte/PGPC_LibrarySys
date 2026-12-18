<?php

namespace Tests\Feature;

use App\Livewire\Components\BookManager\BookCopyModal;
use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BookType;
use App\Models\BorrowingTransaction;
use App\Models\BorrowType;
use App\Models\CatalogImport;
use App\Models\Language;
use App\Models\Publisher;
use App\Models\ReservationWaitlist;
use App\Models\Student;
use App\Queries\StudentCirculation;
use App\Services\AccountManagement;
use App\Services\CatalogSpreadsheetImportService;
use App\Services\ReservationService;
use App\Services\ReservationWaitlistService;
use App\Services\VerificationDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BackendDataIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function student(int $status = 1): Account
    {
        $account = Account::factory()->create(['role_id' => 4, 'status_id' => $status]);
        Student::create(['account_id' => $account->id, 'school_id_number' => 'INTEGRITY-'.$account->id,
            'first_name' => 'Test', 'last_name' => 'Student', 'library_status_id' => 1]);

        return $account;
    }

    private function copy(string $status = 'available'): Book
    {
        $data = BookData::create(['book_title' => 'Preserved history', 'language_id' => Language::first()->id]);
        $detail = BookDetail::create(['book_data_id' => $data->id, 'format' => 'Book', 'call_number' => 'TEST',
            'book_type_id' => BookType::first()->id, 'publisher_id' => Publisher::first()->id]);

        return Book::create(['book_detail_id' => $detail->id, 'book_condition_id' => 2,
            'accession_number' => 'INTEGRITY-'.$detail->id, 'status' => $status]);
    }

    public function test_student_cannot_cancel_someone_elses_reservation(): void
    {
        Notification::fake();
        $owner = $this->student();
        $other = $this->student();
        $book = $this->copy('reserved');
        $reservation = BookReservation::create(['book_id' => $book->id, 'student_id' => $owner->student->id,
            'account_id' => $owner->id, 'reservation_status_id' => 2, 'reservation_date' => now(), 'due_date' => now()->addDay()]);
        try {
            app(ReservationService::class)->cancel($other, $reservation->id);
            $this->fail('Only the owner or authorized staff may cancel.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(2, (int) $reservation->fresh()->reservation_status_id);
        $this->assertSame('reserved', $book->fresh()->status);
        app(ReservationService::class)->cancel($owner, $reservation->id);
        $this->assertSame(4, (int) $reservation->fresh()->reservation_status_id);
    }

    public function test_verification_is_private_and_only_owner_or_reviewer_can_read(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $owner = $this->student(4);
        app(VerificationDocuments::class)->submit($owner, 'school_id', UploadedFile::fake()->image('id.png'), null);
        $student = $owner->fresh()->student;
        Storage::disk('local')->assertExists($student->verification_document_path);
        Storage::disk('public')->assertMissing($student->verification_document_path);
        $url = route('verification.document', $student->id);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->student())->get($url)->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_failed_verification_keeps_old_file_and_cleans_new_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $owner = $this->student(5);
        $old = 'verifications/students/old.png';
        $owner->student->update(['verification_document_path' => $old]);
        Storage::disk('public')->put($old, 'original');
        Account::updating(function ($account) use ($owner) {
            if ($account->id === $owner->id && (int) $account->status_id === 4) {
                throw new \RuntimeException('Injected failure');
            }
        });
        try {
            app(VerificationDocuments::class)->submit($owner, 'school_id', UploadedFile::fake()->image('id.png'), null);
            $this->fail('Submission must roll back.');
        } catch (\RuntimeException $e) {
            $this->assertSame($old, $owner->fresh()->student->verification_document_path);
            $this->assertSame([], Storage::disk('local')->allFiles('verifications'));
            $this->assertSame('original', Storage::disk('public')->get($old));
        }
    }

    public function test_legacy_document_migration_previews_then_verifies_and_is_rerunnable(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $owner = $this->student(4);
        $path = 'verifications/students/legacy.png';
        $owner->student->update(['verification_document_path' => $path]);
        Storage::disk('public')->put($path, 'original');
        $this->artisan('verifications:privatize')->assertSuccessful();
        Storage::disk('public')->assertExists($path);
        $this->artisan('verifications:privatize', ['--apply' => true])->assertSuccessful();
        $this->assertSame('original', Storage::disk('local')->get($path));
        Storage::disk('public')->assertMissing($path);
        $this->artisan('verifications:privatize', ['--apply' => true])->assertSuccessful();
    }

    public function test_deleted_catalog_remains_searchable_in_owned_loan_history(): void
    {
        $owner = $this->student();
        $book = $this->copy();
        $admin = Account::whereHas('librarian')->firstOrFail();
        $loan = BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $owner->student->id,
            'issued_by_id' => $admin->librarian->id, 'borrow_type_id' => BorrowType::first()->id,
            'issued_condition_id' => 2, 'issued_date' => now()->subDays(2), 'due_date' => now(), 'return_date' => now()]);
        $book->delete();
        $book->bookDetail->delete();
        $book->bookDetail->bookData->delete();
        $data = app(StudentCirculation::class)->forStudent($owner, 'preserved');
        $this->assertSame([$loan->id], $data['historyLoans']->getCollection()->modelKeys());
        $this->assertSame('Preserved history', $data['historyLoans']->first()->book->bookDetail->bookData->book_title);
        $this->assertSame(0, app(StudentCirculation::class)->forStudent($this->student())['historyCount']);
    }

    public function test_stale_copy_edit_cannot_override_a_new_loan_and_account_deletion_is_blocked(): void
    {
        Notification::fake();
        $owner = $this->student();
        $book = $this->copy();
        $admin = Account::whereHas('librarian')->firstOrFail();
        $editor = Livewire::actingAs($admin)
            ->test(BookCopyModal::class)
            ->call('openEditCopy', $book->id)->set('location', 'Original shelf');
        $loan = BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $owner->student->id,
            'issued_by_id' => $admin->librarian->id, 'borrow_type_id' => BorrowType::first()->id,
            'issued_condition_id' => 2, 'issued_date' => now(), 'due_date' => now()->addDays(3)]);
        $book->update(['status' => 'borrowed']);
        $editor->call('saveCopy')->assertHasErrors('status');
        $this->assertSame('borrowed', $book->fresh()->status);
        try {
            app(AccountManagement::class)->delete($admin, $owner->id);
            $this->fail('An active borrower must not be deleted.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active loans', $e->getMessage());
        }
        $this->assertFalse($owner->fresh()->trashed());
        $this->assertNull($loan->fresh()->return_date);
    }

    public function test_reminder_queue_failure_rolls_back_marker_and_success_is_not_queued_twice(): void
    {
        $owner = $this->student();
        $book = $this->copy('borrowed');
        $admin = Account::whereHas('librarian')->firstOrFail();
        $loan = BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $owner->student->id,
            'issued_by_id' => $admin->librarian->id, 'borrow_type_id' => BorrowType::first()->id,
            'issued_condition_id' => 2, 'issued_date' => now(), 'due_date' => now()->addDay()]);
        config(['settings.notifications.due_reminder_days' => 2]);
        $fail = true;
        DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with(strtolower($query->sql), 'insert into "jobs"')) {
                throw new \RuntimeException('Injected queue insertion failure');
            }
        });
        try {
            Artisan::call('loans:send-due-reminders');
            $this->fail('Queue insertion must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Injected queue insertion failure', $e->getMessage());
        }
        $this->assertNull($loan->fresh()->due_reminder_for);
        $this->assertDatabaseCount('jobs', 0);
        $fail = false;
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        $jobs = DB::table('jobs')->count();
        $this->assertGreaterThan(0, $jobs);
        $this->assertNotNull($loan->fresh()->due_reminder_for);
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        $this->assertDatabaseCount('jobs', $jobs);
    }

    private function import(array $rows): CatalogImport
    {
        $import = CatalogImport::create(['uploaded_by' => Account::whereHas('librarian')->firstOrFail()->id, 'source_type' => 'csv', 'source_file_name' => 'integrity.csv',
            'status' => 'importing', 'total_rows' => count($rows)]);
        foreach ($rows as $index => $row) {
            $import->rows()->create(['row_number' => $index + 1, 'raw_data' => $row, 'status' => 'pending']);
        }

        return app(CatalogSpreadsheetImportService::class)->commit(Account::whereHas('librarian')->firstOrFail(), $import);
    }

    public function test_same_title_different_authors_stay_separate_and_copies_stay_together(): void
    {
        Notification::fake();
        $import = $this->import([
            ['title' => 'Shared title', 'author' => 'Doe, Jane', 'accession_no' => 'WORK-1'],
            ['title' => 'Shared title', 'author' => 'Roe, John', 'accession_no' => 'WORK-2'],
            ['title' => 'Shared title', 'author' => 'Doe, Jane', 'accession_no' => 'WORK-3'],
            ['title' => 'Shared title', 'author' => 'Doe, Jane', 'edition' => 'Second', 'accession_no' => 'WORK-4'],
        ]);
        $this->assertSame(4, $import->imported_rows);
        $this->assertSame(3, BookData::where('book_title', 'Shared title')->count());
        $this->assertNotSame(Book::where('accession_number', 'WORK-1')->value('book_detail_id'), Book::where('accession_number', 'WORK-4')->value('book_detail_id'));
        $this->assertSame(Book::where('accession_number', 'WORK-1')->value('book_detail_id'), Book::where('accession_number', 'WORK-3')->value('book_detail_id'));
    }

    public function test_row_rollback_does_not_poison_cached_publisher_or_author_ids(): void
    {
        Notification::fake();
        $this->import([['title' => 'Original', 'accession_no' => 'CLASH-1']]);
        $result = $this->import([
            ['title' => 'Will fail', 'accession_no' => 'CLASH1', 'publisher' => 'Rollback Publisher', 'author' => 'Rollback, Author'],
            ['title' => 'Must succeed', 'accession_no' => 'VALID-2', 'publisher' => 'Rollback Publisher', 'author' => 'Rollback, Author'],
        ]);
        $this->assertSame(1, $result->failed_rows);
        $this->assertSame(1, $result->imported_rows);
        $this->assertDatabaseHas('books', ['accession_number' => 'VALID-2']);
    }

    public function test_waitlist_eligibility_query_count_does_not_grow_per_waiter(): void
    {
        $book = $this->copy('borrowed');
        $add = function () use ($book) {
            $account = $this->student();
            $account->reservations_blocked = true;
            $account->save();
            ReservationWaitlist::create(['book_detail_id' => $book->book_detail_id,
                'account_id' => $account->id, 'student_id' => $account->student->id]);
        };
        for ($i = 0; $i < 3; $i++) {
            $add();
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service = app(ReservationWaitlistService::class);
        $this->assertFalse($service->hasEligibleWaiter($book->book_detail_id));
        $small = count(DB::getQueryLog());
        for ($i = 0; $i < 27; $i++) {
            $add();
        }
        DB::flushQueryLog();
        $this->assertFalse($service->hasEligibleWaiter($book->book_detail_id));
        $this->assertLessThanOrEqual($small + 1, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }
}
