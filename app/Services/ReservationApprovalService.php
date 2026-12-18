<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\Student;
use Illuminate\Database\QueryException;

class ReservationApprovalService
{
    public function approve(Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $id) {
            abort_unless(! $actor->isDeactivated() && EmployeeRoleService::can('manage_circulation', $actor), 403);
            $this->performApprove($id);
        }, 'reservation.approve');
    }

    private function performApprove(int $id): void
    {
        $reservation = AuditTrail::transaction('Reservation approved', function () use ($id) {
            $reference = BookReservation::findOrFail($id);
            $detailId = Book::withTrashed()->whereKey($reference->book_id)->value('book_detail_id');
            BookDetail::withTrashed()->whereKey($detailId)->lockForUpdate()->firstOrFail();
            Student::whereKey($reference->student_id)->lockForUpdate()->firstOrFail();
            Book::withTrashed()->whereKey($reference->book_id)->lockForUpdate()->firstOrFail();
            $reservation = BookReservation::lockForUpdate()->findOrFail($id);
            if ($reservation->book_id !== $reference->book_id || $reservation->student_id !== $reference->student_id) {
                throw new \DomainException('The reservation changed. Please retry.');
            }
            $book = Book::withTrashed()->with(['bookDetail' => fn ($q) => $q->withTrashed(), 'bookDetail.bookData' => fn ($q) => $q->withTrashed()])->lockForUpdate()->find($reservation->book_id);
            if ((int) $reservation->reservation_status_id !== 1) {
                throw new \DomainException('Only pending reservations can be approved.');
            }
            if (! $reservation->due_date || $reservation->due_date->isPast()) {
                throw new \DomainException('The pickup deadline has passed.');
            }
            if (! $book || $book->trashed() || ! $book->bookDetail || $book->bookDetail->trashed() || ! $book->bookDetail->bookData || $book->bookDetail->bookData->trashed() || $book->status !== 'reserved') {
                throw new \DomainException('This copy is no longer available for this reservation.');
            }
            $account = $reservation->student?->account;
            if (! $account || ! $account->isApprovedStudent() || $account->reservations_blocked) {
                throw new \DomainException('This account cannot place reservations.');
            }
            if (! ReservationSettings::hasCapacity($reservation->student_id, $reservation->id)) {
                throw new \DomainException('The student has overdue books or has reached the combined loan and reservation limit.');
            }
            if ($book->bookDetail->periodicalIssue && ! $book->bookDetail->periodicalIssue->borrowable) {
                throw new \DomainException('This issue is for library use only.');
            }
            $reservation->update(['reservation_status_id' => 2, 'approved_date' => now()]);

            return $reservation;
        });

        app(ReservationNotificationService::class)->statusChanged($reservation);
    }

    public function approveDue(): void
    {
        if (! ReservationSettings::autoApprove()) {
            return;
        }
        BookReservation::where('reservation_status_id', 1)
            ->where('reservation_date', '<=', now()->subMinutes(ReservationSettings::delayMinutes()))
            ->where('due_date', '>', now())->orderBy('id')->chunkById(100, function ($reservations) {
                foreach ($reservations as $reservation) {
                    try {
                        AuditTrail::asSystem(fn () => $this->performApprove($reservation->id));
                    } catch (QueryException $e) {
                        throw $e;
                    } catch (\DomainException $e) {
                        // Eligibility can change while a reservation waits for approval.
                    }
                }
            });
    }
}
