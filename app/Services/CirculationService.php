<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\BorrowType;
use App\Models\Fine;
use App\Models\FineType;
use App\Models\Student;
use App\Models\UserHistory;
use App\Notifications\Alerts;
use App\Support\EmailUrl;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

class CirculationService
{
    public function slotsRemaining(int $studentId, array $items = []): int
    {
        $fulfilledIds = array_values(array_filter(array_column($items, 'reservation_id')));
        $loans = BorrowingTransaction::where('school_id', $studentId)->whereNull('return_date')->whereNull('lost_at')->count();
        $holds = BookReservation::where('student_id', $studentId)->whereIn('reservation_status_id', [1, 2])->whereNotIn('id', $fulfilledIds)->count();

        return (int) LibrarySettings::get('library_config.max_loan_limit') - $loans - $holds - count($items);
    }

    public function returnBooks(Account $actor, int $studentId, array $ids, array $conditions, array $notes): void
    {
        AuditTrail::forActor($actor, fn () => $this->performReturnBooks($actor, $studentId, $ids, $conditions, $notes), 'CirculationService.returnBooks');
    }

    private function performReturnBooks(Account $actor, int $studentId, array $ids, array $conditions, array $notes): void
    {
        abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canReturn($actor), 403);
        $librarian = $actor->librarian;
        if (! $librarian) {
            throw new \DomainException('A librarian profile is required to record a return.');
        }
        Validator::make(['ids' => $ids, 'conditions' => $conditions, 'notes' => $notes], [
            'ids' => 'required|array|min:1|max:50', 'ids.*' => 'required|integer|distinct|min:1',
            'conditions' => 'required|array', 'conditions.*' => 'required|integer|exists:book_conditions,id',
            'notes' => 'array', 'notes.*' => 'nullable|string|max:500',
        ])->validate();
        $allowed = BookCondition::whereIn('status', ['New', 'Good', 'Fair', 'Damaged'])->get()->keyBy('id');
        foreach ($ids as $id) {
            if (! isset($conditions[$id]) || ! $allowed->has((int) $conditions[$id])) {
                throw new \DomainException('Select a valid return condition for each item.');
            }
            if ($allowed[(int) $conditions[$id]]->status === 'Damaged' && trim($notes[$id] ?? '') === '') {
                throw new \DomainException('Describe the observed damage.');
            }
        }
        $returned = AuditTrail::transaction('Books returned', function () use ($studentId, $ids, $conditions, $notes, $librarian, $allowed) {
            $bookIds = BorrowingTransaction::where('school_id', $studentId)->whereIn('id', $ids)->pluck('book_id');
            $detailIds = Book::withTrashed()->whereIn('id', $bookIds)->pluck('book_detail_id');
            BookDetail::withTrashed()->whereIn('id', $detailIds)->orderBy('id')->lockForUpdate()->get();
            Student::withTrashed()->whereKey($studentId)->lockForUpdate()->firstOrFail();
            $books = Book::withTrashed()->with(['bookDetail' => fn ($q) => $q->withTrashed(), 'bookDetail.bookData' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', $bookIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $loans = BorrowingTransaction::with('borrowType')->where('school_id', $studentId)->whereIn('id', $ids)
                ->whereNull('return_date')->whereNull('lost_at')->orderBy('id')->lockForUpdate()->get();
            if ($loans->count() !== count($ids)) {
                throw new \DomainException('Some selected items were already returned or do not belong to this student. Please review the return again.');
            }
            $result = [];
            foreach ($loans as $loan) {
                $book = $books->get($loan->book_id);
                if (! $book) {
                    throw new \DomainException('The copy record changed. Please reload.');
                }
                if ($book->reservations()->whereIn('reservation_status_id', [1, 2])->exists()) {
                    throw new \DomainException('A returned copy has an active reservation. Please review its circulation record.');
                }
                $condition = $allowed[(int) $conditions[$loan->id]];
                $loan->update(['return_date' => now(), 'received_by_id' => $librarian->id,
                    'return_condition_id' => $condition->id, 'return_condition_note' => trim($notes[$loan->id] ?? '') ?: null]);
                $book->update(['book_condition_id' => $condition->id, 'status' => $condition->status === 'Damaged' ? 'damaged' : 'available']);
                $amount = $loan->isInsideLibrary() ? 0 : app(FineService::class)->overdueAmount($loan->due_date, $book->bookDetail);
                if ($amount > 0) {
                    $type = FineType::where('name', 'Overdue')->value('id');
                    if (! $type) {
                        throw new \DomainException('The Overdue fine type is not configured.');
                    }
                    Fine::create(['borrowing_transaction_id' => $loan->id, 'student_id' => $studentId,
                        'fine_type_id' => $type, 'fine_due_date' => now()->addDays(7), 'amount' => $amount,
                        'note' => 'Overdue fine accumulated for '.app(FineService::class)->overdueDays($loan->due_date).' days.', 'fine_status' => 'unpaid']);
                }
                $result[] = ['title' => $book->bookDetail?->bookData?->book_title ?? 'Returned book',
                    'details' => ['Loan reference' => 'LOAN-'.str_pad((string) $loan->id, 6, '0', STR_PAD_LEFT),
                        'Accession number' => $book->accession_number, 'Returned on' => now('Asia/Manila')->format('M d, Y h:i A'),
                        'Fine assessed' => $amount > 0 ? '₱'.number_format($amount, 2) : 'None']];
            }

            return $result;
        });
        $account = Student::withTrashed()->find($studentId)?->account;
        if ($account) {
            foreach ($returned as $item) {
                try {
                    $account->notify((new Alerts(title: 'Book returned', message: 'Your return has been recorded by the library.', type: 'success',
                        actionUrl: EmailUrl::route('student.borrow'), actionText: 'View loans', bookTitle: $item['title'],
                        channels: ['database', 'mail'], sendSms: true, details: $item['details']))->onConnection('database')->afterCommit());
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    public function dueDate(string $location, string $date, ?int $issueDays = null): Carbon
    {
        $now = now('Asia/Manila');
        if ($location === 'inside_library') {
            return $now->setTime(19, 0);
        }
        $days = max(1, (int) LibrarySettings::get('library_config.loan_period'));
        $valid = Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d|after_or_equal:'.$now->toDateString().'|before_or_equal:'.$now->copy()->addDays($days)->toDateString()])->passes();
        $date = $valid ? $date : $now->copy()->addDays($days)->toDateString();
        $due = $now->copy()->setDateFrom(Carbon::parse($date, 'Asia/Manila'));
        if ($date === $now->toDateString()) {
            $due->endOfDay();
        }

        return $issueDays === null ? $due : $due->min($now->copy()->addDays(max(1, $issueDays)));
    }

    public function checkout(Account $actor, int $studentId, array $items, string $location, string $date): void
    {
        AuditTrail::forActor($actor, fn () => $this->performCheckout($actor, $studentId, $items, $location, $date), 'CirculationService.checkout');
    }

    private function performCheckout(Account $actor, int $studentId, array $items, string $location, string $date): void
    {
        abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canBorrow($actor), 403);
        $librarian = $actor->librarian;
        if (! $librarian) {
            throw new \DomainException('A librarian profile is required to record a loan.');
        }
        Validator::make(['items' => $items, 'location' => $location, 'date' => $date], [
            'items' => 'required|array|min:1|max:50', 'items.*.book_id' => 'required|integer|distinct|min:1',
            'items.*.reservation_id' => 'nullable|integer|min:1', 'location' => 'required|in:take_home,inside_library',
            'date' => $location === 'inside_library' ? 'nullable|string' : 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Manila')->toDateString().'|before_or_equal:'.now('Asia/Manila')->addDays(max(1, (int) LibrarySettings::get('library_config.loan_period')))->toDateString(),
        ])->validate();
        if ($location === 'inside_library' && now('Asia/Manila')->hour >= 19) {
            throw new \DomainException('Inside-library loans cannot be issued at or after 7:00 PM.');
        }

        $borrowed = AuditTrail::transaction('Books checked out', function () use ($studentId, $items, $location, $date, $librarian) {
            $ids = array_column($items, 'book_id');
            $detailIds = Book::whereIn('id', $ids)->pluck('book_detail_id')->unique()->sort()->values();
            BookDetail::whereIn('id', $detailIds)->orderBy('id')->lockForUpdate()->get();
            $student = Student::with(['libraryStatus', 'account'])->lockForUpdate()->findOrFail($studentId);
            if (strtolower($student->libraryStatus?->status ?? '') !== 'active'
                || ! $student->account || $student->account->isDeactivated() || ! $student->account->isApprovedStudent()) {
                throw new \DomainException('This student is not eligible to borrow.');
            }
            $loans = $student->borrowingTransactions()->whereNull('return_date')->whereNull('lost_at');
            if ($this->slotsRemaining($studentId, $items) < 0) {
                throw new \DomainException('The student has reached the combined loan and reservation limit.');
            }
            if ((clone $loans)->where('due_date', '<', now())->exists()) {
                throw new \DomainException('Return overdue items before borrowing.');
            }
            if ($student->fines()->where('fine_status', 'unpaid')->sum('amount') > 0) {
                throw new \DomainException('Settle outstanding unpaid fines before borrowing.');
            }
            if ($student->borrowingTransactions()->whereNotNull('lost_at')->whereNull('lost_resolved_at')->exists()) {
                throw new \DomainException('Borrowing is blocked until the lost book case is resolved.');
            }
            $inside = $location === 'inside_library';
            $type = BorrowType::firstOrCreate(['name' => $inside ? 'Room Use Only' : 'Regular Check-out']);
            usort($items, fn ($a, $b) => $a['book_id'] <=> $b['book_id']);
            $result = [];
            foreach ($items as $item) {
                $book = Book::with(['bookDetail.bookData', 'bookDetail.periodicalIssue', 'condition'])->lockForUpdate()->findOrFail($item['book_id']);
                $detail = $book->bookDetail;
                if (! $detail || ! $detail->bookData || ! $detailIds->contains($detail->id)) {
                    throw new \DomainException('The catalog record changed. Please reload.');
                }
                if (in_array(strtolower($book->condition?->status ?? ''), ['damaged', 'lost'], true)) {
                    throw new \DomainException('A queued copy is damaged or lost.');
                }
                if ($detail->periodicalIssue && ! $detail->periodicalIssue->borrowable && ! $inside) {
                    throw new \DomainException('This issue is for library use only.');
                }
                $reservationId = $item['reservation_id'] ?? null;
                if ($reservationId) {
                    $reservation = BookReservation::lockForUpdate()->findOrFail($reservationId);
                    if ((int) $reservation->student_id !== $studentId || (int) $reservation->book_id !== (int) $book->id
                        || (int) $reservation->reservation_status_id !== 2 || ! $reservation->due_date || $reservation->due_date->isPast() || $book->status !== 'reserved') {
                        throw new \DomainException('The linked reservation is no longer available for checkout.');
                    }
                } elseif ($book->status !== 'available' || $book->reservations()->whereIn('reservation_status_id', [1, 2])->exists()) {
                    throw new \DomainException('A queued book copy is no longer available.');
                }
                if ($book->borrowingTransactions()->whereNull('return_date')->whereNull('lost_at')->exists()) {
                    throw new \DomainException('A queued copy already has an active loan.');
                }
                $due = $this->dueDate($location, $date, $detail->periodicalIssue?->loan_days)->setTimezone(config('app.timezone'));
                $loan = BorrowingTransaction::create(['book_id' => $book->id, 'school_id' => $studentId,
                    'program_at_issue' => $student->program, 'year_level_at_issue' => $student->year_level,
                    'issued_by_id' => $librarian->id, 'book_reservation_id' => $reservationId,
                    'borrow_type_id' => $type->id, 'issued_condition_id' => $book->book_condition_id,
                    'issued_date' => now(), 'due_date' => $due]);
                if (! $inside && trim((string) $detail->isbn) !== '') {
                    UserHistory::recordBorrowing((int) $student->account_id, $detail->isbn);
                }
                if ($reservationId) {
                    $reservation->update(['reservation_status_id' => 3, 'fulfilled_date' => now()]);
                }
                $book->update(['status' => 'borrowed']);
                $result[] = ['title' => $detail->bookData->book_title, 'due' => $due->copy()->setTimezone('Asia/Manila')->format($inside ? 'M d, Y h:i A' : 'M d, Y'),
                    'loan' => 'LOAN-'.str_pad((string) $loan->id, 6, '0', STR_PAD_LEFT), 'accession' => $book->accession_number, 'reserved' => (bool) $reservationId];
            }

            return ['account' => $student->account, 'items' => $result];
        });
        foreach ($borrowed['items'] as $item) {
            try {
                $borrowed['account']->notify((new Alerts(title: 'Book borrowed',
                    message: $item['reserved'] ? 'Your reservation is fulfilled. Return the book by '.$item['due'].'.' : 'Your book has been checked out. Return it by '.$item['due'].'.', type: 'success',
                    actionUrl: EmailUrl::route('student.borrow'), actionText: 'View loans', bookTitle: $item['title'], dueDate: $item['due'],
                    channels: ['database', 'mail'], sendSms: true, details: ['Loan reference' => $item['loan'], 'Accession number' => $item['accession']]))->onConnection('database')->afterCommit());
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
