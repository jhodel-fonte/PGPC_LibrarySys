<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\AccountManagement;

class AccountProfiles
{
    public function student(?Account $actor, ?int $id): ?Account
    {
        if (!$id) {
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
            'student' => fn($q) => $q->withTrashed()->with('libraryStatus'),
            'librarian' => fn($q) => $q->withTrashed(),
        ]);
    }

    public function loans(int $studentId): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\BorrowingTransaction::where('school_id', $studentId)->with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors', 'issuedBy', 'receivedBy', 'borrowType', 'fines',
        ]);
    }

    public function fines(int $studentId): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Fine::where('student_id', $studentId)->with([
            'fineType', 'transaction.book' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
        ]);
    }

    public function reservations(int $studentId): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\BookReservation::where('student_id', $studentId)->with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors', 'reservationStatus',
        ]);
    }

    private function target(?Account $actor, ?int $id): ?Account
    {
        if (! $id) return null;
        $target = Account::withTrashed()->find($id);
        if ($target) app(AccountManagement::class)->authorize($actor, $target, 'view', true);
        return $target;
    }
}
