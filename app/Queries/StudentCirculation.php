<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use Illuminate\Database\Eloquent\Builder;

class StudentCirculation
{
    public function forStudent(Account $actor, string $search = ''): array
    {
        abort_unless($actor->isStudent() && $actor->isApprovedStudent() && ! $actor->isDeactivated(), 403);
        $student = $actor->student;
        abort_unless($student, 404);
        $term = mb_substr(trim($search), 0, 255);
        $active = $this->loans($student->id, $term)->whereNull('return_date')->whereNull('lost_at');
        $history = $this->loans($student->id, $term)->where(fn ($q) => $q->whereNotNull('return_date')->orWhereNotNull('lost_at'));
        $fines = Fine::with(['fineType',
            'transaction.book' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
        ])->where('student_id', $student->id)->orderByDesc('id')->cursorPaginate(10, ['*'], 'fines_page');
        $all = BorrowingTransaction::where('school_id', $student->id);
        $activeAll = (clone $all)->whereNull('return_date')->whereNull('lost_at');
        return [
            'student' => $student,
            'activeLoans' => $active->orderBy('due_date')->orderBy('id')->cursorPaginate(10, ['*'], 'active_page'),
            'historyLoans' => $history->orderByDesc('id')->cursorPaginate(10, ['*'], 'history_page'),
            'fines' => $fines,
            'fineCount' => Fine::where('student_id', $student->id)->count(),
            'activeCount' => (clone $activeAll)->count(),
            'overdueCount' => (clone $activeAll)->where('due_date', '<', now())->count(),
            'historyCount' => (clone $all)->where(fn ($q) => $q->whereNotNull('return_date')->orWhereNotNull('lost_at'))->count(),
            'unpaidFinesTotal' => (float) Fine::where('student_id', $student->id)->where('fine_status', 'unpaid')->sum('amount'),
            'lostBorrowingBlocked' => (clone $all)->whereNotNull('lost_at')->whereNull('lost_resolved_at')->exists(),
        ];
    }

    private function loans(int $studentId, string $term): Builder
    {
        return BorrowingTransaction::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors', 'issuedCondition', 'returnCondition', 'borrowType',
        ])->where('school_id', $studentId)->when($term !== '', function ($query) use ($term) {
            $query->whereHas('book', function ($book) use ($term) {
                $book->withTrashed()->where(function ($q) use ($term) {
                    $q->whereLike('accession_number', '%'.$term.'%')->orWhereHas('bookDetail', function ($detail) use ($term) {
                        $detail->withTrashed()->whereHas('bookData', fn ($data) => $data->withTrashed()->whereLike('book_title', '%'.$term.'%'));
                    });
                });
            });
        });
    }
}
