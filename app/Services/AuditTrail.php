<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\CatalogImport;
use App\Models\Fine;
use App\Models\FinePayment;
use App\Models\Librarian;
use App\Models\ReservationWaitlist;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\SystemSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuditTrail
{
    private static ?Account $actor = null;

    private static bool $explicitActor = false;

    private static bool $systemActor = false;

    private static ?string $groupId = null;

    private static ?string $groupAction = null;

    private const FIELDS = [
        Account::class => ['username', 'role_id', 'status_id', 'reservations_blocked', 'deleted_at'],
        BookData::class => ['book_title', 'subtitle', 'series_title', 'copyright_year', 'deleted_at'],
        BookDetail::class => ['book_data_id', 'isbn', 'issn', 'edition', 'publisher_id', 'call_number', 'daily_fine', 'deleted_at'],
        Book::class => ['book_detail_id', 'accession_number', 'code', 'location', 'status', 'book_condition_id', 'deleted_at'],
        BookReservation::class => ['book_id', 'student_id', 'account_id', 'reservation_status_id', 'reservation_date', 'due_date', 'approved_date', 'fulfilled_date', 'cancelled_date', 'comment', 'deleted_at'],
        BorrowingTransaction::class => ['book_id', 'school_id', 'book_reservation_id', 'issued_by_id', 'issued_date', 'due_date', 'return_date', 'received_by_id', 'borrow_type_id', 'lost_at', 'lost_reported_by_id', 'lost_note', 'lost_resolved_at', 'lost_resolved_by_id', 'lost_resolution_note'],
        Fine::class => ['student_id', 'borrowing_transaction_id', 'fine_type_id', 'amount', 'fine_status', 'paid_at'],
        FinePayment::class => ['fine_id', 'received_by_id', 'payment_date', 'payment_amount', 'receipt_number'],
        SystemSetting::class => ['setting_key'],
        CatalogImport::class => ['status', 'imported_rows', 'failed_rows'],
        StudentImport::class => ['status'],
        ReservationWaitlist::class => ['book_detail_id', 'account_id', 'student_id', 'status', 'book_reservation_id'],
    ];

    public static function register(): void
    {
        $privateFields = [
            Account::class => ['email', 'is_email_verified', 'email_verified_at'],
            Student::class => ['first_name', 'middle_name', 'last_name', 'contact_num', 'phone_verified_at', 'date_of_birth', 'program', 'year_level', 'note', 'school_id_number', 'library_status_id', 'image_url', 'verification_document_path', 'verified_at', 'verified_by', 'verification_remarks'],
            Librarian::class => ['first_name', 'middle_name', 'last_name', 'contact_num', 'school_id_number', 'image_url'],
        ];
        foreach ($privateFields as $model => $fields) {
            $model::updated(function (Model $record) use ($fields) {
                $changed = array_values(array_intersect(array_keys($record->getChanges()), $fields));
                if ($changed) {
                    self::record($record, 'profile_changed', [], ['changed_fields' => $changed]);
                }
            });
        }
        foreach (self::FIELDS as $model => $fields) {
            $model::created(fn (Model $record) => self::record($record, 'created', [], Arr::only($record->getAttributes(), $fields)));
            $model::updated(function (Model $record) use ($fields) {
                if ($record instanceof SystemSetting && in_array($record->setting_key, ['library_config.max_loan_limit', 'library_config.loan_period', 'reservation.max_pickup_days', 'reservation.auto_approve', 'reservation.auto_approve_delay_minutes', 'notifications.due_reminder_days'], true)) {
                    $fields[] = 'setting_value';
                }
                $changes = Arr::only($record->getChanges(), $fields);
                if ($changes !== [] && ! array_key_exists('deleted_at', $changes)) {
                    self::record($record, 'updated', Arr::only($record->getRawOriginal(), array_keys($changes)), $changes);
                }
            });
            $model::deleted(fn (Model $record) => self::record($record, 'deleted', Arr::only($record->getRawOriginal(), $fields), []));
            if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
                $model::restored(fn (Model $record) => self::record($record, 'restored', [], Arr::only($record->getAttributes(), $fields)));
            }
        }
    }

    public static function record(Model $record, string $event, array $old, array $new): void
    {
        $actor = self::$explicitActor ? self::$actor : auth()->user();
        $profile = $actor?->getAuthIdentifier() ? ($actor->librarian ?? $actor->student) : null;
        $name = trim(($profile->first_name ?? '').' '.($profile->last_name ?? ''));
        $context = self::context($record);
        if ($actor?->username) {
            $context['Actor username'] = $actor->username;
        }
        DB::table('audit_logs')->insert([
            'actor_id' => $actor?->getAuthIdentifier(),
            'actor_name' => $name ?: ($actor?->username ?? (self::$systemActor ? 'System' : 'Unauthenticated')),
            'group_id' => self::$groupId,
            'group_action' => self::$groupAction,
            'context' => $context ? json_encode($context, JSON_THROW_ON_ERROR) : null,
            'action' => Str::snake(class_basename($record)).'.'.$event,
            'subject_type' => class_basename($record),
            'subject_id' => (string) $record->getKey(),
            'old_values' => $old ? json_encode($old, JSON_THROW_ON_ERROR) : null,
            'new_values' => $new ? json_encode($new, JSON_THROW_ON_ERROR) : null,
            'created_at' => now('UTC'),
        ]);
    }

    public static function transaction(string $action, callable $callback, int $attempts = 1): mixed
    {
        $previousId = self::$groupId;
        $previousAction = self::$groupAction;
        self::$groupId ??= (string) Str::uuid();
        self::$groupAction ??= $action;
        try {
            return DB::transaction($callback, max(1, min(3, $attempts)));
        } finally {
            self::$groupId = $previousId;
            self::$groupAction = $previousAction;
        }
    }

    /** Scope explicit identity around the complete operation, including lazy export consumption. */
    public static function forActor(?Account $actor, callable $callback, ?string $action = null): mixed
    {
        $previous = [self::$actor, self::$explicitActor, self::$systemActor];
        $previousGroup = [self::$groupId, self::$groupAction];
        if ($action) {
            self::$groupId ??= (string) Str::uuid();
        }
        $outer = ! self::$explicitActor;
        self::$actor = $actor;
        self::$explicitActor = true;
        self::$systemActor = false;
        try {
            return DatabaseIdentity::forActor($actor, $callback);
        } catch (\Throwable $exception) {
            if ($outer && $action && DB::transactionLevel() === 0) {
                $denied = $exception instanceof AuthorizationException
                    || ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 403);
                self::security($action, $denied ? 'denied' : 'failed', $actor, ['reason' => $denied ? 'forbidden' : 'operation_failed'], $denied ? 'security' : 'business');
                if ($denied) {
                    request()->attributes->set('audit.denial_recorded', true);
                }
            }
            throw $exception;
        } finally {
            [self::$actor, self::$explicitActor, self::$systemActor] = $previous;
            [self::$groupId, self::$groupAction] = $previousGroup;
        }
    }

    public static function asSystem(callable $callback): mixed
    {
        $previous = [self::$actor, self::$explicitActor, self::$systemActor];
        self::$actor = null;
        self::$explicitActor = self::$systemActor = true;
        try {
            return DatabaseIdentity::system($callback);
        } finally {
            [self::$actor, self::$explicitActor, self::$systemActor] = $previous;
        }
    }

    /** Only fixed metadata is accepted; no request payloads, credentials or target lookups. */
    public static function security(string $action, string $outcome, ?Account $actor = null, array $context = [], ?string $category = null): void
    {
        $safe = Arr::only($context, ['reason', 'identifier_hash', 'kind', 'import_id', 'notification_id']);
        try {
            DB::table('audit_logs')->insert([
                'actor_id' => $actor?->getKey(),
                'actor_name' => $actor?->username ?: (self::$systemActor ? 'System' : 'Unauthenticated'),
                'action' => $action,
                'category' => $category ?? (str_starts_with($action, 'auth.') ? 'authentication' : 'security'),
                'group_id' => self::$groupId ?? (string) Str::uuid(), 'group_action' => self::$groupAction ?? $action,
                'outcome' => $outcome,
                'subject_type' => null, 'subject_id' => null,
                'context' => $safe ? json_encode($safe, JSON_THROW_ON_ERROR) : null,
                'created_at' => now('UTC'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Action audit unavailable.', [
                'action' => $action, 'outcome' => $outcome, 'actor_id' => $actor?->getKey(), 'context' => $safe,
            ]);
        }
    }

    public static function failedSignIn(string $identifier, string $reason = 'invalid_credentials'): void
    {
        self::security('auth.login', 'failed', null, [
            'reason' => $reason,
            'identifier_hash' => hash_hmac('sha256', mb_strtolower(trim($identifier)), (string) config('app.key')),
        ]);
    }

    public static function businessEvent(string $action, Account $actor, array $context = []): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->getKey(), 'actor_name' => $actor->username,
            'action' => $action, 'category' => 'business', 'outcome' => 'success',
            'subject_type' => null, 'subject_id' => null,
            'group_id' => self::$groupId, 'group_action' => self::$groupAction,
            'context' => json_encode(Arr::only($context, ['kind', 'import_id', 'notification_id']), JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
        ]);
    }

    private static function context(Model $record): array
    {
        $fine = $record instanceof FinePayment && $record->fine_id ? Fine::find($record->fine_id) : ($record instanceof Fine ? $record : null);
        $loan = $fine?->borrowing_transaction_id ? BorrowingTransaction::find($fine->borrowing_transaction_id) : null;
        $book = match (true) {
            $record instanceof Book => $record,
            $record instanceof BookReservation, $record instanceof BorrowingTransaction => $record->book_id ? Book::withTrashed()->find($record->book_id) : null,
            $loan !== null => $loan->book_id ? Book::withTrashed()->find($loan->book_id) : null,
            default => null,
        };
        $detail = $record instanceof BookDetail ? $record : ($book?->book_detail_id ? BookDetail::withTrashed()->find($book->book_detail_id) : null);
        $data = $record instanceof BookData ? $record : ($detail?->book_data_id ? BookData::withTrashed()->find($detail->book_data_id) : null);
        $studentId = match (true) {
            $record instanceof BookReservation, $record instanceof Fine => $record->student_id,
            $record instanceof BorrowingTransaction => $record->school_id,
            $fine !== null => $fine->student_id,
            default => null,
        };
        $student = $studentId ? Student::withTrashed()->find($studentId) : null;
        $studentName = trim(($student->first_name ?? '').' '.($student->last_name ?? ''));

        return array_filter([
            'Book' => $data?->book_title,
            'Accession number' => $book?->accession_number,
            'Book ID' => $book?->getKey(),
            'Student' => $studentName ?: null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    public static function syncRelationship(Model $record, string $name, array $ids, bool $detach = true): void
    {
        DB::transaction(function () use ($record, $name, $ids, $detach) {
            $relation = $record->{$name}();
            $before = $relation->allRelatedIds()->sort()->values()->all();
            $relation->sync($ids, $detach);
            $after = $relation->allRelatedIds()->sort()->values()->all();
            if ($before != $after) {
                self::record($record, $name.'_changed', [$name => $before], [$name => $after]);
            }
        });
    }
}
