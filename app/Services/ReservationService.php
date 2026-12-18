<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

class ReservationService
{
    public function create(Account $actor, int $studentId, int $detailId, ?int $copyId, string $pickupDate, string $comment = '', bool $approved = false): BookReservation
    {
        return AuditTrail::forActor($actor, fn () => $this->performCreate($actor, $studentId, $detailId, $copyId, $pickupDate, $comment, $approved), 'ReservationService.create');
    }

    private function performCreate(Account $actor, int $studentId, int $detailId, ?int $copyId, string $pickupDate, string $comment = '', bool $approved = false): BookReservation
    {
        abort_if($actor->isDeactivated(), 403);
        $staff = EmployeeRoleService::can('manage_circulation', $actor);
        abort_unless($staff || (! $approved && (int) $actor->student?->id === $studentId), 403);
        Validator::make(['date' => $pickupDate, 'comment' => $comment], [
            'date' => 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Manila')->addDay()->toDateString().'|before_or_equal:'.now('Asia/Manila')->addDays(ReservationSettings::maxPickupDays())->toDateString(),
            'comment' => 'string|max:3000',
        ])->validate();
        Validator::make(compact('studentId', 'detailId', 'copyId'), ['studentId' => 'required|integer|exists:students,id', 'detailId' => 'required|integer|exists:book_details,id', 'copyId' => 'nullable|integer|exists:books,id'])->validate();
        app(ReservationWaitlistService::class)->allocate($detailId);
        $reservation = AuditTrail::transaction('Reservation created', function () use ($actor, $studentId, $detailId, $copyId, $pickupDate, $comment, $approved) {
            $detail = BookDetail::whereHas('bookData')->lockForUpdate()->findOrFail($detailId);
            if ($detail->periodicalIssue && ! $detail->periodicalIssue->borrowable) {
                throw new \DomainException('This issue is for library use only.');
            }
            $student = Student::with('account')->lockForUpdate()->findOrFail($studentId);
            $account = $student->account;
            if (! $account || $account->isDeactivated() || ! $account->isApprovedStudent() || $account->reservations_blocked
                || $account->setup_email_required || $account->setup_password_prompt || $student->contact_verification_required) {
                throw new \DomainException('This student account cannot place reservations.');
            }
            if (! ReservationSettings::hasCapacity($studentId)) {
                throw new \DomainException('Return overdue books or reduce your active loans and reservations before reserving.');
            }
            if (BookReservation::where('student_id', $studentId)->whereIn('reservation_status_id', [1, 2])
                ->whereHas('book', fn ($q) => $q->where('book_detail_id', $detailId))->exists()) {
                throw new \DomainException('You already have an active reservation for this item.');
            }
            if (app(ReservationWaitlistService::class)->hasEligibleWaiter($detailId)) {
                throw new \DomainException('Copies are reserved for people already on the waitlist.');
            }
            $book = Book::where('book_detail_id', $detailId)->when($copyId, fn ($q) => $q->whereKey($copyId))
                ->where('status', 'available')->orderBy('id')->lockForUpdate()->first();
            if (! $book || $book->borrowingTransactions()->whereNull('return_date')->whereNull('lost_at')->exists()
                || $book->reservations()->whereIn('reservation_status_id', [1, 2])->exists()) {
                throw new \DomainException('Selected book copy is no longer available.');
            }
            $reservation = BookReservation::create(['book_id' => $book->id, 'student_id' => $studentId, 'account_id' => $account->id,
                'reservation_status_id' => $approved ? 2 : 1, 'reservation_date' => now(), 'approved_date' => $approved ? now() : null,
                'due_date' => Carbon::parse($pickupDate, 'Asia/Manila')->setTime(17, 0)->setTimezone(config('app.timezone')),
                'comment' => trim($comment) ?: 'Reservation submitted to the library']);
            $book->update(['status' => 'reserved']);
            app(ReservationNotificationService::class)->notifyStaff($reservation, $actor->id === $account->id ? null : $actor->id);

            return $reservation;
        });
        app(ReservationNotificationService::class)->created($reservation);

        return $reservation;
    }

    public function cancel(?Account $actor, int $id, string $reason = ''): BookReservation
    {
        return AuditTrail::forActor($actor, fn () => $this->performCancel($actor, $id, $reason), 'ReservationService.cancel');
    }

    private function performCancel(?Account $actor, int $id, string $reason = ''): BookReservation
    {
        abort_unless($actor && ! $actor->isDeactivated(), 403);
        $reservation = AuditTrail::transaction('Reservation cancelled', function () use ($actor, $id, $reason) {
            $reservation = $this->locked($id);
            $staff = EmployeeRoleService::can('manage_circulation', $actor);
            abort_unless($staff || ((int) $reservation->account_id === (int) $actor->id && $actor->isApprovedStudent()), 403);
            if (! in_array((int) $reservation->reservation_status_id, [1, 2], true)) {
                throw new \DomainException('Only active reservations can be cancelled.');
            }
            $reservation->update([
                'reservation_status_id' => 4, 'cancelled_date' => now(),
                'comment' => trim(($reservation->comment ?? '').' | '.($staff ? 'Cancelled by library staff' : 'Cancelled by student').($reason !== '' ? ': '.mb_substr(trim($reason), 0, 500) : '')),
            ]);
            $book = Book::withTrashed()->find($reservation->book_id);
            if ($book && ! $book->trashed() && $book->status === 'reserved'
                && ! $book->reservations()->whereIn('reservation_status_id', [1, 2])->exists()
                && ! $book->borrowingTransactions()->whereNull('return_date')->whereNull('lost_at')->exists()) {
                $book->update(['status' => 'available']);
            }

            return $reservation;
        });
        app(ReservationNotificationService::class)->statusChanged($reservation);

        return $reservation;
    }

    public function extend(?Account $actor, int $id): BookReservation
    {
        return AuditTrail::forActor($actor, fn () => $this->performExtend($actor, $id), 'ReservationService.extend');
    }

    private function performExtend(?Account $actor, int $id): BookReservation
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::can('manage_circulation', $actor), 403);
        $reservation = AuditTrail::transaction('Pickup deadline extended', function () use ($id) {
            $reservation = $this->locked($id);
            if ((int) $reservation->reservation_status_id !== 2 || ! $reservation->due_date || $reservation->due_date->isPast()
                || $reservation->book?->status !== 'reserved') {
                throw new \DomainException('Only a current approved reservation can be extended.');
            }
            $reservation->update(['due_date' => $reservation->due_date->copy()->addDays(3),
                'comment' => trim(($reservation->comment ?? '').' [Pickup deadline extended by staff]')]);

            return $reservation;
        });
        app(ReservationNotificationService::class)->pickupDeadlineExtended($reservation);

        return $reservation;
    }

    private function locked(int $id): BookReservation
    {
        $reference = BookReservation::findOrFail($id);
        $detailId = Book::withTrashed()->whereKey($reference->book_id)->value('book_detail_id');
        BookDetail::withTrashed()->whereKey($detailId)->lockForUpdate()->firstOrFail();
        Student::withTrashed()->whereKey($reference->student_id)->lockForUpdate()->firstOrFail();
        Book::withTrashed()->whereKey($reference->book_id)->lockForUpdate()->firstOrFail();
        $reservation = BookReservation::lockForUpdate()->findOrFail($id);
        if ($reservation->book_id !== $reference->book_id || $reservation->student_id !== $reference->student_id) {
            throw new \DomainException('The reservation changed. Please reload and try again.');
        }

        return $reservation;
    }
}
