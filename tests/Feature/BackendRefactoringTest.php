<?php

namespace Tests\Feature;

use App\Livewire\Components\Usermanager\StudentTable;
use App\Livewire\Pages\Dashboard\BookManager;
use App\Livewire\Pages\Dashboard\Dashboard;
use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookType;
use App\Models\BorrowingTransaction;
use App\Models\BorrowType;
use App\Models\CatalogImport;
use App\Models\Category;
use App\Models\Language;
use App\Models\Librarian;
use App\Models\Publisher;
use App\Models\Student;
use App\Models\StudentImport;
use App\Queries\DashboardReadQuery;
use App\Queries\DashboardSummaryQuery;
use App\Queries\FinePaymentQuery;
use App\Services\AuditTrail;
use App\Services\CatalogCopyService;
use App\Services\CatalogCoverStorage;
use App\Services\CatalogEntryService;
use App\Services\CatalogImportActions;
use App\Services\ExtractMarcData;
use App\Services\StaffAccountCreator;
use App\Services\StaffAccountEditor;
use App\Services\StudentImportActions;
use Carbon\Carbon;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class BackendRefactoringTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): Account
    {
        return Account::whereHas('librarian')->firstOrFail();
    }

    private function copy(): Book
    {
        $data = BookData::create(['book_title' => 'Refactor fixture', 'language_id' => Language::first()->id]);
        $detail = BookDetail::create(['book_data_id' => $data->id, 'book_type_id' => BookType::first()->id,
            'publisher_id' => Publisher::first()->id, 'format' => 'Book', 'call_number' => 'REF']);

        return Book::create(['book_detail_id' => $detail->id, 'book_condition_id' => 2, 'accession_number' => 'REFACTOR-'.$detail->id, 'status' => 'available']);
    }

    public function test_dashboard_uses_four_aggregates_and_recalculates_after_changes(): void
    {
        $actor = $this->admin();
        $query = app(DashboardSummaryQuery::class);
        $aggregates = [];
        DB::listen(function ($event) use (&$aggregates) {
            if (str_contains(strtolower($event->sql), 'sum(case')) {
                $aggregates[] = $event->sql;
            }
        });
        $before = $query->forActor($actor);
        $this->assertCount(4, $aggregates);
        $this->assertSame(Book::count(), $before['copies']);
        $this->assertSame(Student::count(), $before['students']);
        $copy = $this->copy();
        $this->assertSame($before['copies'] + 1, $query->forActor($actor)['copies']);
        $copy->delete();
        $this->assertSame($before['copies'], $query->forActor($actor)['copies']);
    }

    public function test_guest_cannot_call_catalog_write_directly(): void
    {
        $this->expectException(HttpException::class);
        app(CatalogEntryService::class)->create(null, ['catalogKind' => 'equipment', 'bookTitle' => 'Denied', 'accessionNumber' => 'DENIED']);
    }

    public function test_new_reserved_copy_requires_a_real_reservation(): void
    {
        $copy = $this->copy();
        $this->expectException(ValidationException::class);
        app(CatalogCopyService::class)->save($this->admin(), null, $copy->book_detail_id,
            ['accessionNumber' => 'ORPHAN-HOLD', 'uniqueCode' => '', 'conditionId' => 2, 'status' => 'reserved', 'location' => 'Shelf']);
    }

    public function test_cover_paths_cannot_read_or_delete_existing_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('verifications/private.png', 'private');
        Storage::disk('public')->put('book_cover/existing.png', 'keep');
        try {
            app(CatalogCoverStorage::class)->prepare($this->admin(), 'verifications/private.png');
            $this->fail('A caller-supplied storage path must be rejected.');
        } catch (ValidationException $exception) {
            Storage::disk('public')->assertExists('book_cover/existing.png');
            $this->assertSame('private', Storage::disk('local')->get('verifications/private.png'));
        }
    }

    public function test_cover_drafts_are_bound_to_the_actor(): void
    {
        Storage::fake('local');
        $upload = UploadedFile::fake()->image('cover.png');
        $bytes = file_get_contents($upload->getRealPath());
        $draft = app(CatalogCoverStorage::class)->stageBytes($this->admin(), $bytes);
        $this->expectException(ValidationException::class);
        app(CatalogCoverStorage::class)->prepare(Account::factory()->create(['role_id' => 1]), $draft['reference']);
    }

    public function test_explicit_audit_actor_does_not_replace_authenticated_user(): void
    {
        $signedIn = $this->admin();
        $actor = Account::factory()->create(['role_id' => 1]);
        $this->actingAs($signedIn);
        $copy = AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Explicit actor', fn () => $this->copy()));
        $entry = DB::table('audit_logs')->where('subject_type', 'Book')->where('subject_id', (string) $copy->id)->latest('id')->first();
        $this->assertSame($actor->id, (int) $entry->actor_id);
        $this->assertSame($signedIn->id, auth()->id());
        $second = $this->copy();
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'Book', 'subject_id' => (string) $second->id, 'actor_id' => $signedIn->id]);
    }

    public function test_security_audit_discards_unapproved_metadata(): void
    {
        AuditTrail::security('auth.login', 'failed', null, ['reason' => 'invalid_credentials', 'password' => 'secret', 'otp' => '123456']);
        $entry = DB::table('audit_logs')->where('action', 'auth.login')->latest('id')->first();
        $this->assertSame('authentication', $entry->category);
        $this->assertSame('failed', $entry->outcome);
        $this->assertSame(['reason' => 'invalid_credentials'], json_decode($entry->context, true));
        $this->assertNull($entry->subject_id);
    }

    public function test_staff_editor_preserves_head_librarian_role_and_permission_mapping(): void
    {
        $actor = $this->admin();
        $profile = app(StaffAccountCreator::class)->createLibrarian($actor, [
            'firstName' => 'Test', 'lastName' => 'Librarian', 'email' => 'backend-staff@example.com',
            'schoolIdNumber' => 'BACKEND-STAFF', 'role' => 'head_librarian', 'permissions' => [],
        ]);
        $account = app(StaffAccountEditor::class)->updateLibrarian($actor, $profile->account_id, [
            'firstName' => 'Updated', 'lastName' => 'Librarian', 'email' => 'backend-staff@example.com',
            'schoolIdNumber' => 'BACKEND-STAFF', 'role' => 'head_librarian', 'permissions' => ['manage_circulation' => true],
        ]);
        $this->assertSame('Head Librarian', $account->role->name);
        $this->assertTrue($account->hasPermission('borrow_book'));
        $this->assertTrue($account->hasPermission('return_book'));
    }

    public function test_catalog_import_row_inspection_is_owner_scoped(): void
    {
        $actor = $this->admin();
        $other = Account::factory()->create(['role_id' => 1]);
        $import = CatalogImport::create(['uploaded_by' => $other->id, 'source_file_name' => 'private.csv', 'source_type' => 'csv', 'status' => 'reviewing']);
        $row = $import->rows()->create(['row_number' => 1, 'raw_data' => ['title' => 'Private draft'], 'status' => 'pending']);
        $this->assertNull(app(CatalogImportActions::class)->row($actor, $row->id));
    }

    public function test_import_queue_failure_rolls_back_started_state(): void
    {
        $actor = $this->admin();
        $import = StudentImport::create(['uploaded_by' => $actor->id, 'filename' => 'test.csv', 'file_path' => 'student-imports/test.csv', 'status' => 'reviewed']);
        $import->rows()->create(['row_number' => 1, 'data' => [], 'status' => 'pending']);
        Schema::rename('jobs', 'unavailable_jobs');
        try {
            app(StudentImportActions::class)->start($actor, $import->id);
            $this->fail('The queue insertion should fail.');
        } catch (QueryException $exception) {
            $this->assertSame('reviewed', $import->fresh()->status);
        } finally {
            Schema::rename('unavailable_jobs', 'jobs');
        }
    }

    public function test_authentication_events_are_logged_with_nullable_subjects(): void
    {
        $actor = $this->admin();
        event(new Login('web', $actor, false));
        event(new Logout('web', $actor));
        $events = DB::table('audit_logs')->whereIn('action', ['auth.login', 'auth.logout'])->get();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertSame('authentication', $event->category);
            $this->assertSame('success', $event->outcome);
            $this->assertSame((int) $actor->id, (int) $event->actor_id);
            $this->assertNull($event->subject_id);
        }
    }

    public function test_dashboard_read_does_not_query_circulation_without_permission(): void
    {
        $actor = \Mockery::mock(Account::class)->makePartial();
        $actor->shouldReceive('isDeactivated')->andReturn(false);
        $actor->shouldReceive('hasRole')->andReturn(false);
        $actor->shouldReceive('hasPermission')->andReturn(false);
        $actor->setRelation('librarian', new Librarian);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $data = (new DashboardReadQuery($actor))->data();
        $this->assertFalse($data['canViewCirculation']);
        $this->assertSame([], $queries);
    }

    public function test_dashboard_uses_manila_midnight_and_counts_each_loan_once_across_categories(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 16:00:00', 'UTC'));
        $actor = $this->admin();
        $before = (new DashboardReadQuery($actor))->data();
        $account = Account::factory()->create(['role_id' => 4]);
        $student = Student::create(['account_id' => $account->id, 'first_name' => 'Boundary', 'last_name' => 'Student', 'school_id_number' => 'BOUNDARY', 'library_status_id' => 1]);
        $categories = Category::limit(2)->pluck('id');
        foreach (['2026-12-13 16:00:00', '2026-12-14 16:00:00'] as $due) {
            $copy = $this->copy();
            $copy->bookDetail->bookData->categories()->sync($categories);
            BorrowingTransaction::create(['school_id' => $student->id, 'book_id' => $copy->id, 'issued_by_id' => $actor->librarian->id,
                'borrow_type_id' => BorrowType::firstOrFail()->id, 'issued_condition_id' => 2,
                'issued_date' => '2026-12-13 16:00:00', 'due_date' => $due]);
        }
        $totals = app(DashboardSummaryQuery::class)->forActor($actor);
        $this->assertSame(1, $totals['dueToday']);
        $data = (new DashboardReadQuery($actor))->data();
        $this->assertSame($before['categoryDonutTotal'] + 2, $data['categoryDonutTotal']);
        $this->assertSame($data['categoryDonutTotal'], array_sum($data['categoryDonutSeries']));
        $this->assertSame($before['borrowingTrendsSeries'][0]['data'][6] + 2, $data['borrowingTrendsSeries'][0]['data'][6]);
        $this->travelBack();
    }

    public function test_failed_cover_replacement_keeps_old_file_and_discards_new_file(): void
    {
        Storage::fake('public');
        $copy = $this->copy();
        $copy->bookDetail->update(['cover_image' => 'existing.webp']);
        Storage::disk('public')->put('book_cover/existing.webp', 'existing cover');
        $upload = UploadedFile::fake()->image('replacement.png', 20, 30);
        try {
            app(CatalogEntryService::class)->update($this->admin(), ['bookDetailId' => $copy->book_detail_id, 'bookId' => $copy->id,
                'catalogKind' => 'equipment', 'bookTitle' => 'Rejected cover replacement', 'accessionNumber' => $copy->accession_number,
                'status' => 'reserved', 'coverImage' => $upload]);
            $this->fail('A copy cannot become reserved without a real hold.');
        } catch (ValidationException $exception) {
            $this->assertSame('existing.webp', $copy->bookDetail->fresh()->cover_image);
            $this->assertSame(['book_cover/existing.webp'], Storage::disk('public')->allFiles('book_cover'));
        }
    }

    public function test_fine_search_returns_completed_results(): void
    {
        $student = Student::firstOrFail();
        $data = app(FinePaymentQuery::class)->data($this->admin(), null, $student->last_name, now('Asia/Manila')->toDateString());
        $this->assertTrue($data['students']->contains('id', $student->id));
        $this->assertLessThanOrEqual(10, $data['students']->count());
    }

    public function test_main_staff_pages_render_with_lazy_loading_prevented(): void
    {
        $actor = $this->admin()->load(['role', 'status', 'student', 'librarian', 'permissions']);
        $this->actingAs($actor);
        Model::preventLazyLoading();
        try {
            Livewire::test(Dashboard::class)->assertOk();
            Livewire::test(BookManager::class)->assertOk();
            Livewire::test(StudentTable::class)->assertOk();
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_direct_marc_import_requires_an_authorized_actor(): void
    {
        try {
            app(ExtractMarcData::class)->importRecords(null, [['title' => 'Denied MARC fixture']]);
            $this->fail('MARC persistence must not rely on a component permission check.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('book_datas', ['book_title' => 'Denied MARC fixture']);
    }
}
