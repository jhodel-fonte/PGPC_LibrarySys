<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use Carbon\Carbon;

class AccountOverviewQuery
{
    private array $filters;

    private bool $resolved = false;

    private ?Account $account = null;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && true, 403);
        $defaults = [
            'id' => null,
            'borrowingFilter' => 'all',
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    public function user(): ?Account
    {
        if (! $this->resolved) {
            $this->account = app(AccountProfiles::class)->account($this->actor, isset($this->filters['id']) ? (int) $this->filters['id'] : null);
            $this->resolved = true;
        }

        return $this->account;
    }

    public function borrowingStats(): array
    {
        if (! $this->user() || ! $this->user()->student) {
            return [
                'total' => 0,
                'active' => 0,
                'returned' => 0,
                'overdue' => 0,
            ];
        }

        $studentId = $this->user()->student->id;
        $now = Carbon::now();

        $counts = BorrowingTransaction::where('school_id', $studentId)->selectRaw(
            'COUNT(*) as total, SUM(CASE WHEN return_date IS NOT NULL THEN 1 ELSE 0 END) as returned, SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date >= ? THEN 1 ELSE 0 END) as active, SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue', [$now, $now])->first();
        $total = (int) $counts->total;
        $returned = (int) $counts->returned;
        $active = (int) $counts->active;
        $overdue = (int) $counts->overdue;

        return [
            'total' => $total,
            'active' => $active,
            'returned' => $returned,
            'overdue' => $overdue,
        ];
    }

    public function librarianStats(): array
    {
        if (! $this->user() || ! $this->user()->librarian) {
            return ['issued' => 0, 'received' => 0];
        }

        $librarianId = $this->user()->librarian->id;

        return [
            'issued' => BorrowingTransaction::where('issued_by_id', $librarianId)->count(),
            'received' => BorrowingTransaction::where('received_by_id', $librarianId)->count(),
        ];
    }

    public function finesStats(): array
    {
        if (! $this->user() || ! $this->user()->student) {
            return ['total' => 0, 'pending' => 0, 'paid' => 0];
        }

        $studentId = $this->user()->student->id;
        $fines = Fine::where('student_id', $studentId)->selectRaw("COUNT(*) as total_count, SUM(amount) as total, SUM(CASE WHEN fine_status = 'paid' THEN amount ELSE 0 END) as paid, SUM(CASE WHEN fine_status = 'unpaid' THEN amount ELSE 0 END) as pending")->first();
        $total = (float) $fines->total;
        $paid = (float) $fines->paid;
        $pending = (float) $fines->pending;

        return [
            'total' => $total,
            'pending' => max(0, $pending),
            'paid' => $paid,
            'count' => (int) $fines->total_count,
        ];
    }

    public function borrowings()
    {
        if (! $this->user() || ! $this->user()->student) {
            return collect();
        }

        $query = BorrowingTransaction::with([
            'book.bookDetail.bookData',
            'issuedBy',
            'receivedBy',
            'issuedCondition',
            'returnCondition',
            'fines',
        ])
            ->where('school_id', $this->user()->student->id)
            ->latest('issued_date');

        $now = Carbon::now();

        if ($this->filters['borrowingFilter'] === 'active') {
            $query->whereNull('return_date')->whereNull('lost_at')->where('due_date', '>=', $now);
        } elseif ($this->filters['borrowingFilter'] === 'overdue') {
            $query->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', $now);
        } elseif ($this->filters['borrowingFilter'] === 'returned') {
            $query->whereNotNull('return_date');
        }

        return $query->paginate(8, ['*'], 'borrowingPage');
    }

    public function fines()
    {
        if (! $this->user() || ! $this->user()->student) {
            return collect();
        }

        return Fine::with(['fineType', 'transaction.book.bookDetail.bookData'])
            ->where('student_id', $this->user()->student->id)
            ->latest()
            ->paginate(8, ['*'], 'finesPage');
    }

    public function statuses()
    {
        return AccountStatus::orderBy('id')->get();
    }
}
