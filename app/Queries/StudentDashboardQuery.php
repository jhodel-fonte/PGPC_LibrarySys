<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Fine;

class StudentDashboardQuery
{
    public function forActor(?Account $actor): array
    {
        abort_unless($actor && ! $actor->isDeactivated() && $actor->isStudent() && $actor->isApprovedStudent(), 403);
        $studentId = $actor->student?->id;
        // Active loans (books currently checked out: return_date is null)
        $activeLoans = $studentId
            ? BorrowingTransaction::with([
                'book.bookDetail.bookData.authors',
                'issuedCondition',
                'borrowType',
            ])
                ->where('school_id', $studentId)
                ->whereNull('return_date')->whereNull('lost_at')
                ->orderBy('due_date', 'asc')
                ->limit(50)->get()
            : collect();

        // Count metrics
        $counts = BorrowingTransaction::where('school_id', $studentId)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL THEN 1 ELSE 0 END) as active, SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue', [now()])->first();
        $activeCount = (int) $counts->active;
        $overdueCount = (int) $counts->overdue;
        $totalBorrowed = (int) $counts->total;

        $unpaidFines = $studentId
            ? (float) Fine::where('student_id', $studentId)
                ->where('fine_status', 'unpaid')
                ->sum('amount')
            : 0.00;

        // Recent borrowing history (last 5 returned transactions)
        $recentTransactions = $studentId
            ? BorrowingTransaction::with([
                'book.bookDetail.bookData.authors',
                'returnCondition',
                'borrowType',
            ])
                ->where('school_id', $studentId)
                ->whereNotNull('return_date')
                ->orderBy('return_date', 'desc')
                ->take(5)
                ->get()
            : collect();

        $activeReservationsCount = $studentId
            ? BookReservation::where('student_id', $studentId)
                ->whereIn('reservation_status_id', [1, 2])
                ->count()
            : 0;

        return compact('activeLoans', 'activeCount', 'overdueCount', 'totalBorrowed', 'unpaidFines', 'activeReservationsCount', 'recentTransactions');
    }
}
