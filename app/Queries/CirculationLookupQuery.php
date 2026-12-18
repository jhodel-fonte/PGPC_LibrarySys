<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use Carbon\Carbon;

class CirculationLookupQuery
{
    public function __construct(private readonly ?Account $actor)
    {
        abort_unless($actor && ! $actor->isDeactivated() && (EmployeeRoleService::canBorrow($actor) || EmployeeRoleService::canReturn($actor) || EmployeeRoleService::canManageCirculation($actor)), 403);
    }

    public function student(string $code): ?Student
    {
        if (empty($code)) {
            return null;
        }

        $lowerCode = strtolower($code);
        $cleanAlnum = preg_replace('/[^a-zA-Z0-9]/', '', $code);

        // 1. Direct match or case-insensitive on school_id_number
        $student = Student::with(['libraryStatus', 'account'])
            ->whereNull('deleted_at')
            ->whereHas('account', fn ($q) => $q->whereNull('deleted_at'))
            ->where(function ($q) use ($code, $lowerCode, $cleanAlnum) {
                $q->where('school_id_number', $code)
                    ->orWhereRaw('LOWER(school_id_number) = ?', [$lowerCode]);

                if (! empty($cleanAlnum)) {
                    $q->orWhereRaw("LOWER(REPLACE(REPLACE(school_id_number, '-', ''), ' ', '')) = ?", [strtolower($cleanAlnum)]);
                }
            })
            ->first();

        if ($student) {
            return $student;
        }

        // 2. Primary key ID match (if numeric)
        if (is_numeric($code)) {
            $student = Student::with(['libraryStatus', 'account'])
                ->whereNull('deleted_at')
                ->whereHas('account', fn ($q) => $q->whereNull('deleted_at'))
                ->find((int) $code);
            if ($student) {
                return $student;
            }
        }

        // 3. Match via linked Account (username or email)
        $student = Student::with(['libraryStatus', 'account'])
            ->whereNull('deleted_at')
            ->whereHas('account', function ($q) use ($code, $lowerCode) {
                $q->whereNull('deleted_at')
                    ->where(function ($sub) use ($code, $lowerCode) {
                        $sub->where('username', $code)
                            ->orWhereRaw('LOWER(username) = ?', [$lowerCode])
                            ->orWhereRaw('LOWER(email) = ?', [$lowerCode]);
                    });
            })
            ->first();

        return $student;
    }

    public function checkoutCopy(string $code): ?Book
    {
        if (empty($code)) {
            return null;
        }

        $lowerCode = strtolower($code);
        $cleanAlnum = preg_replace('/[^a-zA-Z0-9]/', '', $code);

        $query = Book::with([
            'bookDetail.bookData.authors',
            'bookDetail.bookData.categories',
            'bookDetail.periodicalIssue', 'condition',
        ])->whereNull('deleted_at')
            ->whereHas('bookDetail', fn ($bd) => $bd->whereNull('deleted_at')->whereHas('bookData', fn ($b) => $b->whereNull('deleted_at')));

        // 1. Match by accession_number or code column
        $book = (clone $query)->where(function ($q) use ($code, $lowerCode, $cleanAlnum) {
            $q->where('accession_number', $code)
                ->orWhere('code', $code)
                ->orWhereRaw('LOWER(accession_number) = ?', [$lowerCode])
                ->orWhereRaw('LOWER(code) = ?', [$lowerCode]);

            if (! empty($cleanAlnum)) {
                $q->orWhereRaw("LOWER(REPLACE(REPLACE(accession_number, '-', ''), ' ', '')) = ?", [strtolower($cleanAlnum)])
                    ->orWhereRaw("LOWER(REPLACE(REPLACE(code, '-', ''), ' ', '')) = ?", [strtolower($cleanAlnum)]);
            }
        })->first();

        if ($book) {
            return $book;
        }

        // 2. Match by direct physical copy primary key ID (if numeric)
        if (is_numeric($code)) {
            $book = (clone $query)->find((int) $code);
            if ($book) {
                return $book;
            }
        }

        // 3. Match by ISBN (barcode on physical book)
        $cleanIsbn = preg_replace('/[^0-9X]/i', '', $code);
        if (strlen($cleanIsbn) >= 8) {
            $bookDetail = BookDetail::whereRaw("LOWER(REPLACE(REPLACE(isbn, '-', ''), ' ', '')) = ?", [strtolower($cleanIsbn)])
                ->orWhereRaw('LOWER(isbn) = ?', [$lowerCode])
                ->first();

            if ($bookDetail) {
                // Check for available copy first
                $available = (clone $query)->where('book_detail_id', $bookDetail->id)
                    ->where('status', 'available')
                    ->whereNull('deleted_at')
                    ->first();
                if ($available) {
                    return $available;
                }

                // Fallback to any copy under this detail so the user gets proper status feedback
                $anyCopy = (clone $query)->where('book_detail_id', $bookDetail->id)->first();
                if ($anyCopy) {
                    return $anyCopy;
                }
            }
        }

        // 4. Match by Call Number
        $bookDetail = BookDetail::whereRaw('LOWER(call_number) = ?', [$lowerCode])->first();
        if ($bookDetail) {
            $copy = (clone $query)->where('book_detail_id', $bookDetail->id)
                ->where('status', 'available')
                ->whereNull('deleted_at')
                ->first() ?? (clone $query)->where('book_detail_id', $bookDetail->id)->first();

            if ($copy) {
                return $copy;
            }
        }

        return null;
    }

    public function reservation(string $code): ?BookReservation
    {
        $reference = strtoupper(preg_replace('/\s+/', '', $code));
        if (! preg_match('/^(?:#?RES-|PGPC-RES-?)(\d+)(?:-[A-Z0-9-]+)?$/', $reference, $matches)) {
            return null;
        }

        return BookReservation::with([
            'student.libraryStatus',
            'student.account',
            'book.bookDetail.bookData.authors',
            'book.bookDetail.bookData.categories',
            'book.condition',
        ])->find((int) $matches[1]);
    }

    public function returnCopy(string $code, array $preferredBookIds = []): ?Book
    {
        if (empty($code)) {
            return null;
        }

        $lowerCode = strtolower($code);
        $cleanAlnum = preg_replace('/[^a-zA-Z0-9]/', '', $code);

        $query = Book::withTrashed()->with([
            'bookDetail' => fn ($q) => $q->withTrashed(),
            'bookDetail.bookData.authors',
            'bookDetail.bookData.categories',
            'bookDetail.periodicalIssue', 'condition',
        ]);

        // 1. Match by accession_number or code column
        $book = (clone $query)->where(function ($q) use ($code, $lowerCode, $cleanAlnum) {
            $q->where('accession_number', $code)
                ->orWhere('code', $code)
                ->orWhereRaw('LOWER(accession_number) = ?', [$lowerCode])
                ->orWhereRaw('LOWER(code) = ?', [$lowerCode]);

            if (! empty($cleanAlnum)) {
                $q->orWhereRaw("LOWER(REPLACE(REPLACE(accession_number, '-', ''), ' ', '')) = ?", [strtolower($cleanAlnum)])
                    ->orWhereRaw("LOWER(REPLACE(REPLACE(code, '-', ''), ' ', '')) = ?", [strtolower($cleanAlnum)]);
            }
        })->first();

        if ($book) {
            return $book;
        }

        // 2. Match by direct physical copy primary key ID (if numeric)
        if (is_numeric($code)) {
            $book = (clone $query)->find((int) $code);
            if ($book) {
                return $book;
            }
        }

        // 3. Match by ISBN (barcode on physical book)
        $cleanIsbn = preg_replace('/[^0-9X]/i', '', $code);
        if (strlen($cleanIsbn) >= 8) {
            $bookDetail = BookDetail::withTrashed()->whereRaw("LOWER(REPLACE(REPLACE(isbn, '-', ''), ' ', '')) = ?", [strtolower($cleanIsbn)])
                ->orWhereRaw('LOWER(isbn) = ?', [$lowerCode])
                ->first();

            if ($bookDetail) {
                // If preferred book IDs provided (e.g. books currently checked out by student), match one of those first
                if (! empty($preferredBookIds)) {
                    $preferred = (clone $query)->where('book_detail_id', $bookDetail->id)
                        ->whereIn('id', $preferredBookIds)
                        ->first();
                    if ($preferred) {
                        return $preferred;
                    }
                }

                // Check for borrowed or existing copy
                $copy = (clone $query)->where('book_detail_id', $bookDetail->id)->first();
                if ($copy) {
                    return $copy;
                }
            }
        }

        // 4. Match by Call Number
        $bookDetail = BookDetail::withTrashed()->whereRaw('LOWER(call_number) = ?', [$lowerCode])->first();
        if ($bookDetail) {
            if (! empty($preferredBookIds)) {
                $preferred = (clone $query)->where('book_detail_id', $bookDetail->id)
                    ->whereIn('id', $preferredBookIds)
                    ->first();
                if ($preferred) {
                    return $preferred;
                }
            }

            $copy = (clone $query)->where('book_detail_id', $bookDetail->id)->first();
            if ($copy) {
                return $copy;
            }
        }

        return null;
    }

    public function studentById(?int $id): ?Student
    {
        return Student::with(['libraryStatus', 'account'])->find($id);
    }

    public function activeLoan(int $id): ?BorrowingTransaction
    {
        return BorrowingTransaction::with(['student.libraryStatus', 'student.account'])->whereNull('return_date')->find($id);
    }

    public function loan(?int $id, ?int $studentId = null, bool $required = false, ?bool $lost = null): ?BorrowingTransaction
    {
        $query = BorrowingTransaction::with(['student.libraryStatus', 'student.account', 'book.bookDetail.bookData.authors', 'book.condition', 'borrowType'])
            ->when($studentId !== null, fn ($q) => $q->where('school_id', $studentId));
        if ($lost === true) {
            $query->whereNotNull('lost_at');
        }
        if ($lost === false) {
            $query->whereNull('lost_at')->whereNull('return_date');
        }

        return $required ? $query->findOrFail($id) : $query->find($id);
    }

    public function unresolvedLost(int $studentId): bool
    {
        return BorrowingTransaction::where('school_id', $studentId)->whereNotNull('lost_at')->whereNull('lost_resolved_at')->exists();
    }

    public function overdueCount(int $studentId): int
    {
        return BorrowingTransaction::where('school_id', $studentId)->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', now())->count();
    }

    public function unpaidFines(int $studentId): float
    {
        return (float) Fine::where('student_id', $studentId)->where('fine_status', 'unpaid')->sum('amount');
    }

    public function issueLoanDays(array $ids): array
    {
        return Book::with('bookDetail.periodicalIssue')->whereIn('id', array_slice($ids, 0, 100))->get()
            ->mapWithKeys(fn ($copy) => [$copy->id => $copy->bookDetail?->periodicalIssue?->loan_days])->all();
    }

    public function recoveryConditions()
    {
        return BookCondition::whereIn('status', ['New', 'Good', 'Fair', 'Damaged'])->orderBy('id')->get();
    }

    public function lostLoanForCopy(int $copyId)
    {
        return BorrowingTransaction::with('student')->where('book_id', $copyId)->whereNotNull('lost_at')->whereNull('return_date')->latest('id')->first();
    }

    public function activeLoans(int $studentId)
    {
        return BorrowingTransaction::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData',
            'book.bookDetail.bookData.authors',
            'book.bookDetail.bookData.categories',
        ])
            ->where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->get();
    }

    public function activeLoanForCopy(int $copyId)
    {
        return BorrowingTransaction::with([
            'student',
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData',
            'book.bookDetail.bookData.authors',
            'book.bookDetail.bookData.categories',
        ])
            ->where('book_id', $copyId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->first();
    }

    public function returnTransactionIds(array $copyIds, int $studentId)
    {
        return BorrowingTransaction::whereIn('book_id', $copyIds)
            ->where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->pluck('id')
            ->toArray();
    }

    public function activeLoanCount(int $studentId)
    {
        return BorrowingTransaction::where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->count();
    }

    public function overdueLoans(int $studentId)
    {
        return BorrowingTransaction::where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->where('due_date', '<', Carbon::now())
            ->with(['book' => fn ($q) => $q->withTrashed(), 'book.bookDetail' => fn ($q) => $q->withTrashed()])
            ->get();
    }

    public function lostLoans(int $studentId)
    {
        return BorrowingTransaction::with('book.bookDetail.bookData')
            ->where('school_id', $studentId)->whereNotNull('lost_at')->latest('id')->get();
    }

    public function copyReservationCount(int $copyId): int
    {
        return BookReservation::where('book_id', $copyId)->whereIn('reservation_status_id', [1, 2])->count();
    }

    public function returnPreview(int $studentId, array $ids)
    {
        return BorrowingTransaction::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData',
            'book.bookDetail.bookData.authors',
            'issuedCondition',
        ])->where('school_id', $studentId)->whereNull('return_date')->whereNull('lost_at')->whereIn('id', $ids)->get();
    }
}
