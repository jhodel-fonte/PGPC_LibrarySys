<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookReservation;
use App\Models\OpacCatalogView;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use App\Services\SanitizeInput;
use Illuminate\Database\Eloquent\Builder;

class CirculationSearchQuery
{
    private string $searchQuery;

    private string $activeTab;

    private string $service;

    private int $perPage;

    private array $results = [];

    private int $memberCount = 0;

    private int $bookCount = 0;

    private int $reservationCount = 0;

    public function __construct(?Account $actor, string $query, string $tab, string $service, int $perPage)
    {
        abort_unless($actor && ! $actor->isDeactivated() && ($service === 'check-in' ? EmployeeRoleService::canReturn($actor) : EmployeeRoleService::canBorrow($actor)), 403);
        $this->searchQuery = mb_substr($query, 0, 200);
        $this->activeTab = in_array($tab, ['all', 'members', 'books', 'reservations'], true) ? $tab : 'all';
        $this->service = $service;
        $this->perPage = max(1, min(100, $perPage));
    }

    public function data(): array
    {
        $this->performSearch();

        return ['results' => $this->results, 'memberCount' => $this->memberCount, 'bookCount' => $this->bookCount, 'reservationCount' => $this->reservationCount];
    }

    public function loadInitialData()
    {
        $isCheckIn = ($this->service === 'check-in');

        // Count Members
        if ($isCheckIn) {
            $this->memberCount = Student::whereHas('borrowingTransactions', function ($q) {
                $q->whereNull('return_date')->whereNull('lost_at');
            })->count();
            if ($this->memberCount === 0) {
                $this->memberCount = Student::count();
            }
        } else {
            $this->memberCount = Student::count();
        }

        // Count Books
        if ($isCheckIn) {
            $this->bookCount = Book::whereHas('borrowingTransactions', function ($q) {
                $q->whereNull('return_date')->whereNull('lost_at');
            })->count();
            if ($this->bookCount === 0) {
                $this->bookCount = Book::count();
            }
        } else {
            $this->bookCount = Book::count();
        }

        if ($this->service === 'check-out') {
            $this->reservationCount = $this->pickupReservations()->count();
        }
        $results = [];

        // 1. Fetch Members ordered alphabetically by last_name, first_name
        if ($this->activeTab === 'all' || $this->activeTab === 'members') {
            if ($isCheckIn) {
                $students = Student::with(['libraryStatus', 'account'])
                    ->whereHas('borrowingTransactions', function ($q) {
                        $q->whereNull('return_date')->whereNull('lost_at');
                    })
                    ->orderBy('last_name')
                    ->orderBy('first_name')
                    ->limit($this->perPage)
                    ->get();

                if ($students->isEmpty()) {
                    $students = Student::with(['libraryStatus', 'account'])
                        ->orderBy('last_name')
                        ->orderBy('first_name')
                        ->limit($this->perPage)
                        ->get();
                }
            } else {
                $students = Student::with(['libraryStatus', 'account'])
                    ->orderBy('last_name')
                    ->orderBy('first_name')
                    ->limit($this->perPage)
                    ->get();
            }

            foreach ($students as $student) {
                $results[] = $this->formatStudentResult($student);
            }
        }

        // 2. Fetch pending reservations for checkout.
        if ($this->service === 'check-out' && ($this->activeTab === 'all' || $this->activeTab === 'reservations')) {
            $reservations = $this->pickupReservations()->with([
                'student',
                'book.bookDetail.bookData.authors',
                'reservationStatus',
            ])
                ->orderByDesc('reservation_date')
                ->limit($this->perPage)
                ->get();

            foreach ($reservations as $reservation) {
                $results[] = $this->formatReservationResult($reservation);
            }
        }
        // 2. Fetch Books ordered alphabetically by title
        if ($this->activeTab === 'all' || $this->activeTab === 'books') {
            if ($isCheckIn) {
                $books = Book::with(['bookDetail.bookData.authors'])
                    ->whereHas('bookDetail.bookData')
                    ->whereHas('borrowingTransactions', function ($q) {
                        $q->whereNull('return_date')->whereNull('lost_at');
                    })
                    ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                    ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
                    ->orderBy('book_datas.book_title')
                    ->select('books.*')
                    ->limit($this->perPage)
                    ->get();

                if ($books->isEmpty()) {
                    $books = Book::with(['bookDetail.bookData.authors'])
                        ->whereHas('bookDetail.bookData')
                        ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                        ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
                        ->orderBy('book_datas.book_title')
                        ->select('books.*')
                        ->limit($this->perPage)
                        ->get();
                }
            } else {
                $books = Book::with(['bookDetail.bookData.authors'])
                    ->whereHas('bookDetail.bookData')
                    ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                    ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
                    ->orderBy('book_datas.book_title')
                    ->select('books.*')
                    ->limit($this->perPage)
                    ->get();
            }

            foreach ($books as $book) {
                $results[] = $this->formatBookResult($book);
            }
        }

        $this->results = $results;

    }

    public function performSearch()
    {
        $rawQuery = trim($this->searchQuery);
        if (strlen($rawQuery) < 1) {
            $this->loadInitialData();

            return;
        }

        $searchTerm = $rawQuery;

        // 1. Search Members via Laravel Scout (Student model & Account model)
        $studentKeys = Student::search($searchTerm)->keys();
        $accountKeys = Account::search($searchTerm)->keys();

        $membersQuery = Student::where(function ($q) use ($studentKeys, $accountKeys, $searchTerm) {
            $hasCondition = false;

            if ($studentKeys->isNotEmpty()) {
                $q->whereIn('students.id', $studentKeys);
                $hasCondition = true;
            }

            if ($accountKeys->isNotEmpty()) {
                $hasCondition ? $q->orWhereIn('students.account_id', $accountKeys) : $q->whereIn('students.account_id', $accountKeys);
                $hasCondition = true;
            }

            // Fallback for multi-word full name search (e.g. "Juan Dela Cruz")
            if (str_contains($searchTerm, ' ')) {
                $clean = SanitizeInput::escapeLike($searchTerm);
                if ($hasCondition) {
                    $q->orWhereRaw("CONCAT(first_name, ' ', last_name) ILIKE ?", ["%{$clean}%"])
                        ->orWhereRaw("CONCAT(first_name, ' ', middle_name, ' ', last_name) ILIKE ?", ["%{$clean}%"]);
                } else {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) ILIKE ?", ["%{$clean}%"])
                        ->orWhereRaw("CONCAT(first_name, ' ', middle_name, ' ', last_name) ILIKE ?", ["%{$clean}%"]);
                    $hasCondition = true;
                }
            }

            if (! $hasCondition) {
                $q->whereRaw('1 = 0');
            }
        });

        // 2. Search Books via Laravel Scout (Book copy attributes & OpacCatalogView bibliographic attributes)
        $copyKeys = Book::search($searchTerm)->keys();
        $detailKeys = OpacCatalogView::search($searchTerm)->keys();

        $booksQuery = Book::where(function ($q) use ($copyKeys, $detailKeys) {
            if ($copyKeys->isNotEmpty() && $detailKeys->isNotEmpty()) {
                $q->whereIn('books.id', $copyKeys)
                    ->orWhereIn('books.book_detail_id', $detailKeys);
            } elseif ($copyKeys->isNotEmpty()) {
                $q->whereIn('books.id', $copyKeys);
            } elseif ($detailKeys->isNotEmpty()) {
                $q->whereIn('books.book_detail_id', $detailKeys);
            } else {
                $q->whereRaw('1 = 0');
            }
        });

        $reservationsQuery = null;
        if ($this->service === 'check-out') {
            $reservationTerm = preg_replace('/[^0-9]/', '', $searchTerm);
            $likeTerm = '%'.$searchTerm.'%';

            $reservationsQuery = $this->pickupReservations()
                ->where(function ($q) use ($likeTerm, $reservationTerm) {
                    if ($reservationTerm !== '') {
                        $q->orWhereRaw('CAST(id AS TEXT) LIKE ?', ['%'.$reservationTerm.'%']);
                    }

                    $q->orWhereHas('student', function ($student) use ($likeTerm) {
                        $student->where('first_name', 'like', $likeTerm)
                            ->orWhere('last_name', 'like', $likeTerm)
                            ->orWhere('school_id_number', 'like', $likeTerm);
                    })->orWhereHas('book', function ($book) use ($likeTerm) {
                        $book->where('accession_number', 'like', $likeTerm)
                            ->orWhereHas('bookDetail.bookData', function ($bookData) use ($likeTerm) {
                                $bookData->where('book_title', 'like', $likeTerm);
                            });
                    });
                });
        }
        // Compute counts
        $this->memberCount = $membersQuery->count();
        $this->bookCount = $booksQuery->count();
        $this->reservationCount = $reservationsQuery ? $reservationsQuery->count() : 0;

        $results = [];

        // 1. Fetch Members if tab matches
        if ($this->activeTab === 'all' || $this->activeTab === 'members') {
            $students = $membersQuery->with(['libraryStatus', 'account'])
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->limit($this->perPage)
                ->get();

            foreach ($students as $student) {
                $results[] = $this->formatStudentResult($student);
            }
        }

        // 2. Fetch pending reservations if tab matches.
        if ($reservationsQuery && ($this->activeTab === 'all' || $this->activeTab === 'reservations')) {
            $reservations = $reservationsQuery->with([
                'student',
                'book.bookDetail.bookData.authors',
                'reservationStatus',
            ])->orderByDesc('reservation_date')->limit($this->perPage)->get();

            foreach ($reservations as $reservation) {
                $results[] = $this->formatReservationResult($reservation);
            }
        }
        // 2. Fetch Books if tab matches
        if ($this->activeTab === 'all' || $this->activeTab === 'books') {
            $books = $booksQuery->with(['bookDetail.bookData.authors'])
                ->limit($this->perPage)
                ->get();

            foreach ($books as $book) {
                $results[] = $this->formatBookResult($book);
            }
        }

        $this->results = $results;

    }

    private function pickupReservations(): Builder
    {
        return BookReservation::where('reservation_status_id', 2)
            ->where(fn ($query) => $query->whereNull('due_date')->orWhere('due_date', '>', now()))
            ->whereHas('student')
            ->whereHas('book', fn ($query) => $query->where('status', 'reserved'));
    }

    protected function formatStudentResult($student): array
    {
        return [
            'type' => 'member',
            'id' => $student->id,
            'code' => $student->school_id_number,
            'title' => trim($student->first_name.' '.($student->middle_name ? $student->middle_name.' ' : '').$student->last_name),
            'subtitle' => trim(($student->program ?? '').' - '.($student->year_level ?? '')),
            'email' => $student->account ? $student->account->email : '',
            'status' => $student->libraryStatus ? $student->libraryStatus->status : 'Active',
            'icon' => 'user',
        ];
    }

    protected function formatReservationResult(BookReservation $reservation): array
    {
        $bookData = $reservation->book?->bookDetail?->bookData;
        $studentName = trim(($reservation->student?->first_name ?? '').' '.($reservation->student?->last_name ?? '')) ?: 'Unknown student';

        return [
            'type' => 'reservation',
            'id' => $reservation->id,
            'code' => '#RES-'.str_pad($reservation->id, 5, '0', STR_PAD_LEFT),
            'title' => $studentName,
            'subtitle' => $bookData?->book_title ?? 'Unknown book',
            'student_id' => $reservation->student?->school_id_number ?? 'No student ID',
            'accession' => $reservation->book?->accession_number ?? 'No accession number',
            'status' => $reservation->reservationStatus?->status ?? 'Pending',
        ];
    }

    protected function formatBookResult($book): array
    {
        $detail = $book->bookDetail;
        $data = $detail ? $detail->bookData : null;
        $authorName = 'Unknown Author';
        if ($data && $data->authors->isNotEmpty()) {
            $authorName = $data->authors->map(function ($a) {
                return trim($a->first_name.' '.$a->last_name);
            })->implode(', ');
        }

        $titleWords = explode(' ', $data ? $data->book_title : 'BOOK');
        $codeInitials = '';
        foreach ($titleWords as $word) {
            $codeInitials .= strtoupper(substr($word, 0, 1));
            if (strlen($codeInitials) >= 4) {
                break;
            }
        }

        return [
            'type' => 'book',
            'id' => $book->id,
            'code' => $book->accession_number ?: $book->code,
            'title' => $data ? $data->book_title : 'Unknown Book',
            'subtitle' => trim($authorName.' · Accession No. '.($book->accession_number ?? 'N/A')),
            'barcode' => $book->code,
            'code_tag' => $codeInitials ?: 'BOOK',
            'cover_url' => $detail ? $detail->cover_url : null,
            'icon' => 'book-open',
        ];
    }
}
