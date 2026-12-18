<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\BookReservation;

class ReservationConfirmationQuery
{
    public function forActor(?Account $actor, string $reference): ?BookReservation
    {
        if (! $actor || $actor->isDeactivated() || ! $actor->isStudent() || ! $actor->isApprovedStudent()) {
            return null;
        }
        if (! preg_match('/^[0-9]{1,20}$/D', $reference) || ! $actor?->student) {
            return null;
        }

        $studentId = $actor->student->id;

        return BookReservation::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors',
            'book.bookDetail.bookData.categories',
            'student',
            'reservationStatus',
        ])->where(function ($query) use ($studentId, $actor) {
            $query->where(function ($query) use ($studentId, $actor) {
                $query->where('student_id', $studentId)->where(function ($query) use ($actor) {
                    $query->whereNull('account_id')->orWhere('account_id', $actor->id);
                });
            })->orWhere(function ($query) use ($actor) {
                $query->whereNull('student_id')->where('account_id', $actor->id);
            });
        })->find(ltrim($reference, '0') ?: '0');
    }
}
