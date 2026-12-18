<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureEmailVerified;
use App\Jobs\ProcessStudentImport;
use App\Livewire\Forms\EditBookForm;
use App\Livewire\Pages\Dashboard\CheckOutBook;
use App\Livewire\Pages\Dashboard\StudentDetail;
use App\Livewire\Pages\Dashboard\UserApprovals;
use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BookType;
use App\Models\BorrowingTransaction;
use App\Models\BorrowType;
use App\Models\Language;
use App\Models\Permission;
use App\Models\Publisher;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\UserHistory;
use App\Notifications\VerifyAccountEmail;
use App\Queries\AccountProfiles;
use App\Services\AccountManagement;
use App\Services\ApplicantReview;
use App\Services\CirculationService;
use App\Services\ExtractMarcData;
use App\Services\FineService;
use App\Services\LostBookService;
use App\Services\ReservationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecondPassRemediationTest extends TestCase
{
    use RefreshDatabase;

    private function student(int $status = 1): Account
    {
        $account = Account::factory()->create(['role_id' => 4, 'status_id' => $status]);
        Student::create(['account_id' => $account->id, 'school_id_number' => 'SECOND-'.$account->id,
            'first_name' => 'Test', 'last_name' => 'Student', 'library_status_id' => 1]);

        return $account;
    }

    private function copy(string $status = 'available'): Book
    {
        $data = BookData::create(['book_title' => 'Second pass title', 'language_id' => Language::first()->id]);
        $detail = BookDetail::create(['book_data_id' => $data->id, 'format' => 'Book', 'call_number' => 'SECOND',
            'book_type_id' => BookType::first()->id, 'publisher_id' => Publisher::first()->id]);

        return Book::create(['book_detail_id' => $detail->id, 'book_condition_id' => 2,
            'accession_number' => 'SECOND-'.$detail->id, 'status' => $status]);
    }

    public function test_verification_alias_redirects_and_signed_link_marks_both_fields(): void
    {
        Notification::fake();
        $account = $this->student();
        $account->update(['is_email_verified' => false, 'email_verified_at' => null]);
        $this->assertSame(EnsureEmailVerified::class, app('router')->getMiddleware()['verified']);
        $this->actingAs($account)->get(route('student.profile'))->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertOk();
        $this->post(route('verification.send'))->assertRedirect();
        Notification::assertSentTo($account, VerifyAccountEmail::class);
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $account->id, 'hash' => sha1($account->email)]);
        $this->get($url)->assertRedirect();
        $this->assertTrue($account->fresh()->hasVerifiedEmail());
    }

    public function test_approval_queue_failure_rolls_back_review_and_allows_retry(): void
    {
        $admin = Account::whereHas('librarian')->firstOrFail();
        $account = $this->student(4);
        $account->student->update(['verification_document_path' => 'verifications/private.png']);
        $fail = true;
        DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with(strtolower($query->sql), 'insert into "jobs"')) {
                throw new \RuntimeException('Queue unavailable');
            }
        });
        try {
            app(ApplicantReview::class)->review($admin, [$account->id], 'approved');
            $this->fail('Approval must fail atomically.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Queue unavailable', $e->getMessage());
        }
        $this->assertSame(4, (int) $account->fresh()->status_id);
        $this->assertNull($account->fresh()->student->verified_at);
        $this->assertDatabaseCount('jobs', 0);
        $fail = false;
        $this->assertCount(1, app(ApplicantReview::class)->review($admin, [$account->id], 'approved'));
        $this->assertSame(1, (int) $account->fresh()->status_id);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertCount(0, app(ApplicantReview::class)->review($admin, [$account->id], 'approved'));
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_combined_limit_rejects_extra_copy_but_counts_fulfilled_hold_once(): void
    {
        Notification::fake();
        config(['settings.library_config.max_loan_limit' => 1]);
        $account = $this->student();
        $admin = Account::whereHas('librarian')->firstOrFail();
        $held = $this->copy('reserved');
        $extra = $this->copy();
        $reservation = BookReservation::create(['book_id' => $held->id, 'student_id' => $account->student->id,
            'account_id' => $account->id, 'reservation_status_id' => 2, 'reservation_date' => now(), 'due_date' => now()->addDay()]);
        $service = app(CirculationService::class);
        $this->assertSame(0, $service->slotsRemaining($account->student->id));
        try {
            $service->checkout($admin, $account->student->id, [['book_id' => $extra->id]], 'take_home', now('Asia/Manila')->addDay()->toDateString());
            $this->fail('The hold already uses the final slot.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('combined', $e->getMessage());
        }
        $this->assertSame('available', $extra->fresh()->status);
        Livewire::actingAs($admin)->withQueryParams(['reservation' => $reservation->id])->test(CheckOutBook::class)
            ->call('confirmCheckout', now('Asia/Manila')->addDay()->toDateString())->assertDispatched('checkout-completed');
        $this->assertSame(3, (int) $reservation->fresh()->reservation_status_id);
        $this->assertSame(0, $service->slotsRemaining($account->student->id));
    }

    public function test_formatted_view_and_borrow_share_one_history_key(): void
    {
        $account = $this->student();
        UserHistory::upsertHighestRating($account->id, '978-0-14-032872-1', 1);
        UserHistory::recordBorrowing($account->id, '9780140328721');
        $this->assertSame(1, UserHistory::where('user_id', $account->id)->count());
        $this->assertSame(2, UserHistory::where('user_id', $account->id)->firstOrFail()->rating);
        UserHistory::recordBorrowing($account->id, 'invalid');
        $this->assertSame(1, UserHistory::where('user_id', $account->id)->count());
    }

    public function test_fines_use_manila_calendar_days_across_utc_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 00:15', 'Asia/Manila'));
        $fine = app(FineService::class);
        $this->assertSame(1, $fine->overdueDays(Carbon::parse('2026-11-27 15:59:00', 'UTC')));
        $this->assertSame(0, $fine->overdueDays(Carbon::parse('2026-11-27 16:00:00', 'UTC')));
    }

    public function test_deleted_title_can_still_have_its_active_loan_reported_lost(): void
    {
        $account = $this->student();
        $admin = Account::whereHas('librarian')->firstOrFail();
        $book = $this->copy('borrowed');
        $loan = BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $account->student->id,
            'issued_by_id' => $admin->librarian->id, 'borrow_type_id' => BorrowType::first()->id,
            'issued_condition_id' => 2, 'issued_date' => now(), 'due_date' => now()->addDay()]);
        $detail = $book->bookDetail;
        $book->delete();
        $detail->delete();
        $detail->bookData->delete();
        app(LostBookService::class)->report($account->student->id, $loan->id, $admin, 'Reported missing');
        $this->assertNotNull($loan->fresh()->lost_at);
        $this->assertSame('lost', $book->fresh()->status);
    }

    public function test_profile_pages_do_not_load_full_history_and_totals_cover_all_pages(): void
    {
        $account = $this->student();
        $admin = Account::whereHas('librarian')->firstOrFail();
        $book = $this->copy();
        for ($i = 0; $i < 23; $i++) {
            BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $account->student->id,
                'issued_by_id' => $admin->librarian->id, 'borrow_type_id' => BorrowType::first()->id,
                'issued_condition_id' => 2, 'issued_date' => now()->subDays(2), 'due_date' => now(), 'return_date' => now()]);
        }
        $profile = app(AccountProfiles::class)->student($account, $account->id);
        $this->assertFalse($profile->student->relationLoaded('borrowingTransactions'));
        $this->assertFalse($profile->student->relationLoaded('fines'));
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $account->id])
            ->assertSet('circulationHistory', fn ($page) => $page->total() === 23 && $page->count() === 10)
            ->call('setPage', 3, 'profile_history')
            ->assertSet('circulationHistory', fn ($page) => $page->count() === 3);
    }

    public function test_password_change_revokes_other_sessions_only_for_the_target_account(): void
    {
        config(['session.driver' => 'database']);
        $account = $this->student();
        $other = $this->student();
        foreach (['old-one' => $account->id, 'old-two' => $account->id, 'unrelated' => $other->id] as $id => $userId) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $userId, 'payload' => base64_encode(serialize([])), 'last_activity' => time()]);
        }
        $account->update(['password_hash' => Hash::make('Changed-password123')]);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $account->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_profile_audit_records_field_names_without_private_values(): void
    {
        $account = $this->student();
        $account->student->update(['note' => 'Private medical information']);
        $event = DB::table('audit_logs')->where('action', 'student.profile_changed')->where('subject_id', (string) $account->student->id)->orderByDesc('id')->first();
        $this->assertContains('note', json_decode($event->new_values, true)['changed_fields']);
        $this->assertStringNotContainsString('Private medical information', json_encode($event));
    }

    public function test_invalid_copy_status_is_rejected_in_shared_model_guard(): void
    {
        $book = $this->copy();
        $this->expectException(ValidationException::class);
        $book->validateCopyState($book->book_condition_id, 'invented-state');
    }

    public function test_lookup_rejects_browser_supplied_metadata_before_any_http_request(): void
    {
        Http::fake();
        $book = $this->copy();
        $admin = Account::whereHas('librarian')->firstOrFail();
        Livewire::actingAs($admin)->test(EditBookForm::class, ['id' => $book->book_detail_id])
            ->call('lookupIsbn', '9780140328721', ['title' => 'Injected title'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_invitation_queue_failure_does_not_leave_an_imported_account(): void
    {
        $admin = Account::whereHas('librarian')->firstOrFail();
        $import = StudentImport::create(['uploaded_by' => $admin->id, 'filename' => 'atomic.csv', 'status' => 'importing']);
        $row = $import->rows()->create(['row_number' => 2, 'status' => 'pending', 'data' => ['school_id_number' => 'ATOMIC-IMPORT', 'first_name' => 'Atomic', 'last_name' => 'Student', 'email' => 'atomic-import@example.test']]);
        DB::listen(function ($query) {
            if (str_starts_with(strtolower($query->sql), 'insert into "jobs"')) {
                throw new \RuntimeException('Injected invitation queue failure');
            }
        });
        (new ProcessStudentImport($import->id))->handle();
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertDatabaseMissing('accounts', ['email' => 'atomic-import@example.test']);
        $this->assertDatabaseMissing('students', ['school_id_number' => 'ATOMIC-IMPORT']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_marc_unknown_publisher_is_repeatable_but_different_publishers_stay_separate(): void
    {
        $record = ['title' => 'Unidentified publication', 'year' => '2024', 'author_list' => ['Test Writer']];
        $service = app(ExtractMarcData::class);
        $first = $service->importRecords(Account::whereHas('librarian')->firstOrFail(), [$record]);
        $this->assertSame(1, $first['imported_count'], json_encode($first));
        $repeat = $service->importRecords(Account::whereHas('librarian')->firstOrFail(), [$record]);
        $this->assertSame(1, $repeat['skipped_count'], json_encode($repeat));
        $different = $service->importRecords(Account::whereHas('librarian')->firstOrFail(), [$record + ['publisher' => 'Different Publishing House']]);
        $this->assertSame(1, $different['imported_count'], json_encode($different));
        $this->assertSame(2, BookData::where('book_title', $record['title'])->count());
    }

    public function test_fourth_reservation_is_allowed_when_combined_limit_is_four(): void
    {
        Notification::fake();
        config(['settings.library_config.max_loan_limit' => 4]);
        $account = $this->student();
        for ($i = 0; $i < 3; $i++) {
            $book = $this->copy('reserved');
            BookReservation::create(['book_id' => $book->id, 'student_id' => $account->student->id,
                'account_id' => $account->id, 'reservation_status_id' => 2, 'reservation_date' => now(), 'due_date' => now()->addDay()]);
        }
        $fourth = $this->copy();
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $account->id, 'isProfile' => true])
            ->set('selectedBookId', $fourth->id)->set('reservePickupDays', 1)->call('confirmProfileReservation')->assertHasNoErrors();
        $this->assertSame(4, BookReservation::where('student_id', $account->student->id)->whereIn('reservation_status_id', [1, 2])->count());
        $this->assertSame(0, app(CirculationService::class)->slotsRemaining($account->student->id));
    }

    public function test_view_only_staff_cannot_review_applicants_or_block_reservations(): void
    {
        $actor = Account::factory()->create(['role_id' => 3]);
        $actor->librarian()->create(['school_id_number' => 'VIEW-ONLY-'.$actor->id, 'first_name' => 'Read', 'last_name' => 'Only']);
        $permissions = Permission::whereIn('name', ['manage_users', 'edit_students', 'view_students'])->get();
        foreach ($permissions as $permission) {
            $actor->permissions()->attach($permission->id, ['is_allowed' => $permission->name === 'view_students']);
        }
        $target = $this->student(4);
        $target->student->update(['verification_document_path' => 'verifications/private.png']);
        Livewire::actingAs($actor)->test(UserApprovals::class)
            ->call('approveApplicant', $target->id)->assertForbidden();
        try {
            app(AccountManagement::class)->setReservationBlock($actor, $target->id, true);
            $this->fail('View permission must not authorize reservation blocking.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(4, (int) $target->fresh()->status_id);
        $this->assertFalse((bool) $target->fresh()->reservations_blocked);
    }

    public function test_opac_reservation_reports_unexpected_failure_without_query_details(): void
    {
        $account = $this->student();
        $book = $this->copy();
        $this->mock(ReservationService::class, function ($mock) {
            $mock->shouldReceive('create')->once()->andThrow(new \RuntimeException('SQLSTATE private query details'));
        });
        $this->actingAs($account)->postJson(route('opac.reserve', $book->book_detail_id), ['pickup_date' => now('Asia/Manila')->addDay()->toDateString()])
            ->assertStatus(500)->assertJsonPath('message', 'The reservation could not be completed. Please try again.')->assertDontSee('SQLSTATE');
    }

    public function test_unverified_email_cannot_bypass_guard_using_public_opac_action(): void
    {
        $account = $this->student();
        $account->update(['is_email_verified' => false, 'email_verified_at' => null]);
        $book = $this->copy();
        $this->actingAs($account)->postJson(route('opac.reserve', $book->book_detail_id), ['pickup_date' => now('Asia/Manila')->addDay()->toDateString()])
            ->assertForbidden()->assertJsonPath('redirect', route('verification.notice'));
        $this->assertDatabaseMissing('book_reservations', ['student_id' => $account->student->id]);
    }
}
