<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookDetail;
use App\Models\BorrowingTransaction;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use Carbon\Carbon;

class BorrowedListQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageCirculation($actor), 403);
        $defaults = [
            'search' => '',
            'activeTab' => 'all',
            'bookDetailId' => '',
            'filterProgram' => '',
            'filterYearLevel' => '',
            'sort' => [
                'column' => 'borrowed_date',
                'direction' => 'desc',
            ],
            'perPage' => 10,
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $sort = is_array($this->filters['sort']) ? $this->filters['sort'] : [];
        $this->filters['sort'] = ['column' => $sort['column'] ?? 'borrowed_date', 'direction' => in_array($sort['direction'] ?? '', ['asc', 'desc'], true) ? $sort['direction'] : 'desc'];
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    public function data(): array
    {
        abort_unless(EmployeeRoleService::canManageCirculation($this->actor), 403);
        $bookDetail = null;
        if ($this->filters['bookDetailId'] !== '') {
            abort_unless(ctype_digit($this->filters['bookDetailId']) && (int) $this->filters['bookDetailId'] > 0, 404);
            $bookDetail = BookDetail::withTrashed()->with(['bookData' => fn ($q) => $q->withTrashed()])->findOrFail((int) $this->filters['bookDetailId']);
        }
        $base = BorrowingTransaction::query();
        if ($bookDetail) {
            $base->whereIn('borrowing_transactions.book_id', Book::withTrashed()->where('book_detail_id', $bookDetail->id)->select('id'));
        }
        $query = (clone $base)
            ->with([
                'student' => fn ($q) => $q->withTrashed(),
                'student.account',
                'book' => fn ($q) => $q->withTrashed(),
                'book.bookDetail' => fn ($q) => $q->withTrashed(),
                'book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
                'issuedBy',
                'receivedBy',
            ]);

        // Tab Filtering
        if ($this->filters['activeTab'] === 'active') {
            $query->whereNull('borrowing_transactions.return_date')->whereNull('borrowing_transactions.lost_at');
        } elseif ($this->filters['activeTab'] === 'overdue') {
            $query->whereNull('borrowing_transactions.return_date')->whereNull('borrowing_transactions.lost_at')
                ->where('borrowing_transactions.due_date', '<', Carbon::now());
        } elseif ($this->filters['activeTab'] === 'returned') {
            $query->whereNotNull('borrowing_transactions.return_date');
        }

        // Dropdown Filters
        if (! empty($this->filters['filterProgram'])) {
            $query->whereHas('student', function ($sQ) {
                $sQ->withTrashed()->where('program', $this->filters['filterProgram']);
            });
        }

        if (! empty($this->filters['filterYearLevel'])) {
            $query->whereHas('student', function ($sQ) {
                $sQ->withTrashed()->where('year_level', $this->filters['filterYearLevel']);
            });
        }

        // Search Term (Book Title, Accession, Student Name, School ID)
        if (! empty(trim($this->filters['search']))) {
            $term = '%'.trim($this->filters['search']).'%';
            $query->where(function ($q) use ($term) {
                $q->whereHas('book', function ($bQ) use ($term) {
                    $bQ->withTrashed()->where('accession_number', 'like', $term)
                        ->orWhereHas('bookDetail', function ($detail) use ($term) {
                            $detail->withTrashed()->whereHas('bookData', fn ($data) => $data->withTrashed()->where('book_title', 'like', $term));
                        });
                })->orWhereHas('student', function ($sQ) use ($term) {
                    $sQ->withTrashed()->where('first_name', 'like', $term)
                        ->orWhere('last_name', 'like', $term)
                        ->orWhere('school_id_number', 'like', $term);
                });
            });
        }

        // Sorting
        match ($this->filters['sort']['column']) {
            'student' => $query->join('students', 'borrowing_transactions.school_id', '=', 'students.id')
                ->orderBy('students.first_name', $this->filters['sort']['direction'])
                ->select('borrowing_transactions.*'),
            'book' => $query->join('books', 'borrowing_transactions.book_id', '=', 'books.id')
                ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
                ->orderBy('book_datas.book_title', $this->filters['sort']['direction'])
                ->select('borrowing_transactions.*'),
            'borrowed_date' => $query->orderBy('borrowing_transactions.issued_date', $this->filters['sort']['direction']),
            'due_date' => $query->orderBy('borrowing_transactions.due_date', $this->filters['sort']['direction']),
            'status' => $query->orderBy('borrowing_transactions.return_date', $this->filters['sort']['direction']),
            default => $query->orderBy('borrowing_transactions.issued_date', $this->filters['sort']['direction']),
        };

        $borrowings = $query->orderBy('borrowing_transactions.id', $this->filters['sort']['direction'])->paginate($this->filters['perPage']);

        // Counts for tabs
        $activeCount = (clone $base)->whereNull('return_date')->whereNull('lost_at')->count();
        $overdueCount = (clone $base)->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', Carbon::now())->count();
        $returnedCount = (clone $base)->whereNotNull('return_date')->count();
        $totalHistoryCount = (clone $base)->count();

        // Available programs for filter dropdown
        $programs = Student::distinct()->whereNotNull('program')->orderBy('program')->pluck('program')->toArray();

        $routePrefix = EmployeeRoleService::getRoutePrefix($this->actor);

        return [
            'borrowings' => $borrowings,
            'activeCount' => $activeCount,
            'overdueCount' => $overdueCount,
            'returnedCount' => $returnedCount,
            'totalHistoryCount' => $totalHistoryCount,
            'programs' => $programs,
            'routePrefix' => $routePrefix,
            'bookDetail' => $bookDetail,
        ];
    }
}
