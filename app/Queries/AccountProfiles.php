<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\Book;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use App\Models\Student;
use App\Services\AccountManagement;
use App\Services\EmployeeRoleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AccountProfiles
{
    public function editable(?Account $actor, int $id, string $kind): Account
    {
        abort_unless(in_array($kind, ['student', 'librarian'], true), 422);
        $target = Account::withTrashed()->with(['student' => fn ($q) => $q->withTrashed(), 'librarian' => fn ($q) => $q->withTrashed(), 'role', 'permissions'])->findOrFail($id);
        app(AccountManagement::class)->authorize($actor, $target, 'edit');
        abort_unless($target->{$kind}, 404);

        return $target;
    }

    public function student(?Account $actor, ?int $id): ?Account
    {
        if (! $id) {
            return null;
        }

        $target = $this->target($actor, $id);

        return $target?->load([
            'role',
            'status',
            'student' => fn ($q) => $q->withTrashed()->with('libraryStatus'),
        ]);
    }

    public function librarian(?Account $actor, ?int $id): ?Account
    {
        $target = $this->target($actor, $id);

        return $target?->load([
            'role',
            'status',
            'librarian' => fn ($q) => $q->withTrashed()->withCount(['issuedTransactions', 'receivedTransactions', 'receivedPayments']),
            'permissions',
        ]);
    }

    public function account(?Account $actor, ?int $id): ?Account
    {
        $target = $this->target($actor, $id);

        return $target?->load([
            'role',
            'status',
            'student' => fn ($q) => $q->withTrashed()->with('libraryStatus'),
            'librarian' => fn ($q) => $q->withTrashed(),
        ]);
    }

    private function loansBuilder(?Account $actor, int $studentId): Builder
    {
        $this->authorizeStudent($actor, $studentId);

        return BorrowingTransaction::where('school_id', $studentId)->with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors', 'issuedBy', 'receivedBy', 'borrowType', 'fines',
        ]);
    }

    private function finesBuilder(?Account $actor, int $studentId): Builder
    {
        $this->authorizeStudent($actor, $studentId);

        return Fine::where('student_id', $studentId)->with([
            'fineType', 'transaction.book' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
        ]);
    }

    private function reservationsBuilder(?Account $actor, int $studentId): Builder
    {
        $this->authorizeStudent($actor, $studentId);

        return BookReservation::where('student_id', $studentId)->with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors', 'reservationStatus',
        ]);
    }

    private function target(?Account $actor, ?int $id): ?Account
    {
        if (! $id) {
            return null;
        }
        $target = Account::withTrashed()->find($id);
        if ($target) {
            app(AccountManagement::class)->authorize($actor, $target, 'view', true);
        }

        return $target;
    }

    private function authorizeStudent(?Account $actor, int $studentId): void
    {
        abort_unless($actor && ! $actor->isDeactivated(), 403);
        if (! $studentId) {
            return;
        }
        $student = Student::withTrashed()->with(['account' => fn ($q) => $q->withTrashed()])->findOrFail($studentId);
        abort_unless($student->account, 404);
        app(AccountManagement::class)->authorize($actor, $student->account, 'view', true);
    }

    public function activeLoans(?Account $actor, int $studentId)
    {
        return $this->loansBuilder($actor, $studentId)->whereNull('return_date')->whereNull('lost_at')
            ->orderByDesc('issued_date')->orderByDesc('id')->paginate(10, ['*'], 'profile_active');
    }

    public function circulationCounts(?Account $actor, int $studentId): array
    {
        $counts = $this->loansBuilder($actor, $studentId)->withoutEagerLoads()->selectRaw(
            'COUNT(*) AS total, SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL THEN 1 ELSE 0 END) AS active, '.
            'SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date < ? THEN 1 ELSE 0 END) AS overdue', [now()]
        )->first();

        return ['total' => (int) $counts->total, 'active' => (int) $counts->active, 'overdue' => (int) $counts->overdue];
    }

    public function unpaidFinesTotal(?Account $actor, int $studentId): float
    {
        return (float) $this->finesBuilder($actor, $studentId)->where('fine_status', 'unpaid')->sum('amount');
    }

    public function fines(?Account $actor, int $studentId)
    {
        return $this->finesBuilder($actor, $studentId)->orderByDesc('id')->paginate(10, ['*'], 'profile_fines');
    }

    public function fine(?Account $actor, int $studentId, ?int $id): ?Fine
    {
        return $this->finesBuilder($actor, $studentId)->find($id);
    }

    public function recentActivity(?Account $actor, int $studentId)
    {
        return $this->loansBuilder($actor, $studentId)->orderByRaw('COALESCE(return_date, issued_date, created_at) DESC')->orderByDesc('id')->limit(6)->get();
    }

    public function history(?Account $actor, int $studentId)
    {
        return $this->loansBuilder($actor, $studentId)->orderByDesc('issued_date')->orderByDesc('id')->paginate(10, ['*'], 'profile_history');
    }

    public function reservations(?Account $actor, int $studentId, bool $active = true)
    {
        $query = $this->reservationsBuilder($actor, $studentId);
        $active ? $query->whereIn('reservation_status_id', [1, 2]) : $query->whereNotIn('reservation_status_id', [1, 2]);

        return $query->orderByDesc('id')->paginate(10, ['*'], $active ? 'profile_holds' : 'profile_past_holds');
    }

    public function activeReservationCount(?Account $actor, int $studentId): int
    {
        return $this->reservationsBuilder($actor, $studentId)->whereIn('reservation_status_id', [1, 2])->count();
    }

    public function statuses(?Account $actor)
    {
        abort_unless($actor && ! $actor->isDeactivated(), 403);

        return AccountStatus::orderBy('id')->get();
    }

    public function lifecycle(?Account $actor, int $id, string $kind, string $action = 'delete'): ?Account
    {
        abort_unless($actor && ! $actor->isDeactivated(), 403);
        abort_unless(in_array($kind, ['student', 'librarian'], true), 422);
        $target = Account::withTrashed()->whereHas($kind, fn ($q) => $q->withTrashed())
            ->with([$kind => fn ($q) => $q->withTrashed()])->find($id);
        if (! $target) {
            return null;
        }
        app(AccountManagement::class)->authorize($actor, $target, $action);
        if ($target->student) {
            $target->student->loadCount(['borrowingTransactions as active_loans_count' => fn ($q) => $q->whereNull('return_date')->whereNull('lost_at')]);
        }

        return $target;
    }

    public function availableBooks(?Account $actor, string $search)
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageCirculation($actor), 403);
        $term = mb_substr(trim($search), 0, 200);
        if (strlen($term) < 2) {
            return collect();
        }

        return Book::with(['bookDetail.bookData.authors'])
            ->whereNull('deleted_at')
            ->where('status', 'available')
            ->whereNotIn(DB::raw('LOWER(status)'), ['disabled', 'archived'])
            ->whereHas('bookDetail', fn ($bd) => $bd->whereNull('deleted_at')->whereDoesntHave('periodicalIssue', fn ($issue) => $issue->where('borrowable', false))->whereHas('bookData', fn ($b) => $b->whereNull('deleted_at')))
            ->where(function ($q) use ($term) {
                $q->where('accession_number', 'like', "%{$term}%")
                    ->orWhereHas('bookDetail.bookData', function ($b) use ($term) {
                        $b->where('book_title', 'like', "%{$term}%");
                    });
            })
            ->limit(6)
            ->get();
    }
}
