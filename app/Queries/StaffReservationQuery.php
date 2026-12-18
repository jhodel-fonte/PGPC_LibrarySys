<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookReservation;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class StaffReservationQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageCirculation($actor), 403);
        $defaults = [
            'search' => '',
            'statusFilter' => 'all',
            'timeFilter' => 'all',
            'sortColumn' => 'reservation_date',
            'sortDirection' => 'desc',
            'perPage' => 10,
            'selectedReservationId' => null,
            'createSearchStudent' => '',
            'createSearchBook' => '',
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    protected function activeReservationsBaseQuery()
    {
        return BookReservation::query()
            ->whereHas('student', function ($q) {
                $q->whereNull('deleted_at')
                    ->whereHas('account', fn ($aq) => $aq->whereNull('deleted_at'));
            });
    }

    public function stats(): array
    {
        $base = $this->activeReservationsBaseQuery();
        $total = (clone $base)->count();
        $pending = (clone $base)->where('reservation_status_id', 1)->count();
        $approved = (clone $base)->where('reservation_status_id', 2)->count();
        $fulfilled = (clone $base)->where('reservation_status_id', 3)->count();
        $cancelled = (clone $base)->whereIn('reservation_status_id', [4, 5])->count();

        return [
            'total' => $total,
            'pending' => $pending,
            'approved' => $approved,
            'fulfilled' => $fulfilled,
            'cancelled' => $cancelled,
        ];
    }

    public function reservations()
    {
        $query = $this->activeReservationsBaseQuery()
            ->with([
                'book' => fn ($q) => $q->withTrashed(),
                'book.bookDetail' => fn ($q) => $q->withTrashed(),
                'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
                'book.bookDetail.bookData.authors',
                'book.condition',
                'student.account',
                'reservationStatus',
            ]);

        // 1. Search Query
        $term = trim($this->filters['search']);
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->whereHas('book', function ($book) use ($term) {
                    $book->withTrashed()->whereHas('bookDetail', function ($detail) use ($term) {
                        $detail->withTrashed()->whereHas('bookData', function ($b) use ($term) {
                            $b->withTrashed()
                                ->where('book_title', 'like', "%{$term}%")
                                ->orWhere('isbn', 'like', "%{$term}%")
                                ->orWhere('call_number', 'like', "%{$term}%");
                        });
                    });
                })
                    ->orWhereHas('book', function ($b) use ($term) {
                        $b->withTrashed();
                        $b->where('accession_number', 'like', "%{$term}%")
                            ->orWhere('code', 'like', "%{$term}%");
                    })
                    ->orWhereHas('student', function ($s) use ($term) {
                        $s->where('first_name', 'like', "%{$term}%")
                            ->orWhere('last_name', 'like', "%{$term}%")
                            ->orWhere('school_id_number', 'like', "%{$term}%");
                    })
                    ->orWhere('comment', 'like', "%{$term}%")
                    ->orWhereRaw('CAST(book_reservations.id AS TEXT) LIKE ?', ["%{$term}%"]);
            });
        }

        // 2. Status Filter
        if ($this->filters['statusFilter'] !== 'all') {
            $statusMap = [
                'pending' => 1,
                'approved' => 2,
                'fulfilled' => 3,
                'cancelled' => 4,
                'expired' => 5,
            ];

            if (isset($statusMap[$this->filters['statusFilter']])) {
                $query->where('reservation_status_id', $statusMap[$this->filters['statusFilter']]);
            }
        }

        // 3. Time Filter
        $now = Carbon::now('Asia/Manila');
        $range = match ($this->filters['timeFilter']) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->addDay()->startOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->startOfWeek()->addWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->startOfMonth()->addMonth()],
            default => null,
        };
        if ($range) {
            $query->where('reservation_date', '>=', $range[0]->utc())->where('reservation_date', '<', $range[1]->utc());
        }

        // 4. Sorting
        $column = in_array($this->filters['sortColumn'], ['reservation_date', 'due_date', 'id', 'created_at'], true)
            ? $this->filters['sortColumn']
            : 'reservation_date';

        $direction = in_array($this->filters['sortDirection'], ['asc', 'desc'], true) ? $this->filters['sortDirection'] : 'desc';
        $query->orderBy($column, $direction);
        if ($column !== 'id') {
            $query->orderBy('id', $direction);
        }

        return $query->cursorPaginate($this->filters['perPage'], ['*'], 'page');
    }

    public function selectedReservation(): ?BookReservation
    {
        if (! $this->filters['selectedReservationId']) {
            return null;
        }

        return BookReservation::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData.authors',
            'book.bookDetail.bookData.categories',
            'book.bookDetail.publisher',
            'book.condition',
            'student.account',
            'student.libraryStatus',
            'reservationStatus',
            'borrowingTransactions.issuedBy',
        ])->find($this->filters['selectedReservationId']);
    }

    public function searchedStudents()
    {
        $term = trim($this->filters['createSearchStudent']);
        if (strlen($term) < 2) {
            return collect();
        }

        return Student::whereNull('deleted_at')
            ->whereHas('account', fn ($aq) => $aq->whereNull('deleted_at'))
            ->where(function ($q) use ($term) {
                $q->where('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('school_id_number', 'like', "%{$term}%");
            })
            ->limit(5)
            ->get();
    }

    public function searchedBooks()
    {
        $term = trim($this->filters['createSearchBook']);
        if (strlen($term) < 2) {
            return collect();
        }

        return Book::with(['bookDetail.bookData'])
            ->whereNull('deleted_at')
            ->where('status', 'available')
            ->whereNotIn(DB::raw('LOWER(status)'), ['disabled', 'archived'])
            ->whereHas('bookDetail', fn ($bd) => $bd->whereNull('deleted_at')->whereDoesntHave('periodicalIssue', fn ($issue) => $issue->where('borrowable', false))->whereHas('bookData', fn ($b) => $b->whereNull('deleted_at')))
            ->where(function ($q) use ($term) {
                $q->where('accession_number', 'like', "%{$term}%")
                    ->orWhereHas('bookDetail.bookData', function ($b) use ($term) {
                        $b->where('book_title', 'like', "%{$term}%");
                    });
            })
            ->limit(5)
            ->get();
    }

    public function student(?int $id): ?Student
    {
        return $id ? Student::with('account')->find($id) : null;
    }

    public function copy(?int $id): ?Book
    {
        return $id ? Book::with('bookDetail.bookData.authors')->find($id) : null;
    }

    public function reservation(int $id): BookReservation
    {
        return BookReservation::with('book.bookDetail.bookData')->findOrFail($id);
    }
}
