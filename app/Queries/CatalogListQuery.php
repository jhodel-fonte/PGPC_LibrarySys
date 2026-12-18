<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookDetail;
use App\Models\OpacCatalogView;
use App\Services\EmployeeRoleService;

class CatalogListQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && $actor->can('viewAny', Book::class), 403);
        $defaults = [
            'search' => '',
            'inventoryView' => 'Titles',
            'catalogFilter' => 'all',
            'activeTab' => 'All Copies',
            'perPage' => 10,
            'sort' => [
                'column' => 'id',
                'direction' => 'desc',
            ],
            'filterLocation' => '',
            'filterCondition' => '',
            'filterStatus' => '',
            'filterAuthor' => '',
            'filterYear' => '',
            'viewingBookId' => null,
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    private function buildQuery()
    {
        $isSuperAdmin = EmployeeRoleService::isAdmin($this->actor);
        $isDeletedTab = $isSuperAdmin && $this->filters['activeTab'] === 'Deleted';

        if (! $isSuperAdmin && $this->filters['activeTab'] === 'Deleted') {
            $this->filters['activeTab'] = 'All Copies';
        }

        $relations = [
            'condition',
            'borrowingTransactions' => fn ($q) => $q->whereNotNull('lost_at')->whereNull('return_date')->orderByDesc('id'),
            'bookDetail' => fn ($q) => $isDeletedTab ? $q->withTrashed() : $q->whereNull('deleted_at'),
            'bookDetail.periodicalIssue',
            'bookDetail.bookData.authors',
            'bookDetail.bookData.categories',
            'bookDetail.publisher',
        ];

        if ($this->filters['inventoryView'] === 'Titles') {
            $relations['bookDetail.books'] = fn ($q) => $isDeletedTab ? $q->onlyTrashed() : $q->whereNull('deleted_at');
            $relations['bookDetail.books.borrowingTransactions'] = fn ($q) => $q->whereNotNull('lost_at')->whereNull('return_date')->orderByDesc('id');
        }

        $query = ($isDeletedTab ? Book::onlyTrashed() : Book::whereNull('books.deleted_at'))
            ->with($relations)
            ->select('books.*');

        if (! $isDeletedTab) {
            $query->whereHas('bookDetail', fn ($detail) => $detail->whereHas('bookData'));
        }

        $query->whereHas('bookDetail', function ($detail) use ($isDeletedTab) {
            if ($isDeletedTab) {
                $detail->withTrashed();
            }
            $this->applyCatalogType($detail);
        });

        if ($this->filters['inventoryView'] === 'Titles') {
            $representativeCopies = ($isDeletedTab ? Book::onlyTrashed() : Book::whereNull('deleted_at'))
                ->selectRaw('MIN(id) as id')
                ->groupBy('book_detail_id');

            $query->joinSub($representativeCopies, 'primary_books', function ($join) {
                $join->on('books.id', '=', 'primary_books.id');
            });
        }

        // Search Query (via Laravel Scout Database Driver)
        if (! empty($this->filters['search'])) {
            $searchTerm = trim($this->filters['search']);

            // 1. Search copy-level attributes via Scout on Book (accession_number, code, location, status)
            $copyIds = Book::search($searchTerm)
                ->query(fn ($q) => $isDeletedTab ? $q->onlyTrashed() : $q->whereNull('deleted_at'))
                ->keys();

            // 2. Search bibliographic & catalog attributes via Scout on OpacCatalogView (title, authors, categories, isbn, call_number, publisher)
            $detailIds = BookDetail::whereHas('bookData', fn ($q) => $q->where('book_title', 'ilike', '%'.$searchTerm.'%'))->pluck('id')
                ->merge(OpacCatalogView::search($searchTerm)->keys())->unique();

            // 3. Search condition status (e.g. Good, Fair, Damaged)
            $conditionIds = BookCondition::where('status', 'ilike', '%'.$searchTerm.'%')->pluck('id')->toArray();

            $query->where(function ($q) use ($copyIds, $detailIds, $conditionIds) {
                $q->whereIn('books.id', $copyIds)
                    ->orWhereIn('books.book_detail_id', $detailIds);

                if (! empty($conditionIds)) {
                    $q->orWhereIn('books.book_condition_id', $conditionIds);
                }
            });
        }

        // Active Tab Filter
        if ($this->filters['activeTab'] === 'Available') {
            $this->filters['inventoryView'] === 'Titles'
                ? $query->whereHas('bookDetail.books', fn ($q) => $q->whereNull('deleted_at')->where('status', 'available'))
                : $query->whereNull('books.deleted_at')->where('books.status', 'available');
        } elseif ($this->filters['activeTab'] === 'Borrowed') {
            $this->filters['inventoryView'] === 'Titles'
                ? $query->whereHas('bookDetail.books', fn ($q) => $q->whereNull('deleted_at')->where('status', 'borrowed'))
                : $query->whereNull('books.deleted_at')->where('books.status', 'borrowed');
        } elseif ($this->filters['activeTab'] === 'Damaged/Lost') {
            if ($this->filters['inventoryView'] === 'Titles') {
                $query->whereHas('bookDetail.books', function ($q) {
                    $q->whereNull('deleted_at')
                        ->where(function ($sub) {
                            $sub->whereIn('book_condition_id', [4, 5])
                                ->orWhereIn('status', ['damaged', 'lost']);
                        });
                });
            } else {
                $query->whereNull('books.deleted_at')
                    ->where(function ($dq) {
                        $dq->whereIn('books.book_condition_id', [4, 5])
                            ->orWhereIn('books.status', ['damaged', 'lost']);
                    });
            }
        } elseif ($isDeletedTab) {
            if ($this->filters['inventoryView'] === 'Titles') {
                $query->whereHas('bookDetail', fn ($q) => $q->withTrashed()->whereHas('books', fn ($copies) => $copies->onlyTrashed()));
            } else {
                $query->onlyTrashed();
            }
        } else {
            // 'All Copies' or any other tab: strictly exclude soft-deleted copies
            $query->whereNull('books.deleted_at');
        }

        // Dropdown Filters
        if (! empty($this->filters['filterLocation'])) {
            $query->where('books.location', $this->filters['filterLocation']);
        }
        if (! empty($this->filters['filterCondition'])) {
            $query->where('books.book_condition_id', $this->filters['filterCondition']);
        }
        if (! empty($this->filters['filterStatus'])) {
            $query->where('books.status', $this->filters['filterStatus']);
        }
        if (! empty($this->filters['filterAuthor'])) {
            $authorVal = '%'.trim($this->filters['filterAuthor']).'%';
            $query->whereHas('bookDetail.bookData.authors', function ($aq) use ($authorVal) {
                $aq->where('first_name', 'like', $authorVal)
                    ->orWhere('last_name', 'like', $authorVal);
            });
        }
        if (! empty($this->filters['filterYear'])) {
            $query->whereHas('bookDetail', function ($dq) {
                $dq->where('publication_year', $this->filters['filterYear']);
            });
        }

        // Sorting
        $sortColumn = $this->filters['sort']['column'];
        $sortDirection = in_array($this->filters['sort']['direction'] ?? '', ['asc', 'desc'], true) ? $this->filters['sort']['direction'] : 'desc';

        if ($sortColumn === 'book_title') {
            $query->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
                ->select('books.*')
                ->orderBy('book_datas.book_title', $sortDirection);
        } elseif ($sortColumn === 'isbn') {
            $query->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
                ->select('books.*')
                ->orderBy('book_details.isbn', $sortDirection);
        } elseif ($sortColumn === 'condition') {
            $query->join('book_conditions', 'books.book_condition_id', '=', 'book_conditions.id')
                ->select('books.*')
                ->orderBy('book_conditions.status', $sortDirection);
        } elseif (in_array($sortColumn, ['accession_number', 'code', 'location', 'status', 'created_at', 'id'])) {
            $query->orderBy("books.{$sortColumn}", $sortDirection);
        } else {
            $query->orderBy('books.id', $sortDirection);
        }

        return $query->orderBy('books.id', $sortDirection);
    }

    private function applyCatalogType($query): void
    {
        match ($this->filters['catalogFilter']) {
            'books' => $query->where('catalog_kind', 'book'),
            'magazine' => $query->where('catalog_kind', 'magazine'),
            'journal' => $query->where('catalog_kind', 'journal'),
            'physical' => $query->whereNotIn('catalog_kind', ['book', 'magazine', 'journal']),
            default => null,
        };
    }

    public function exportSheets(): array
    {
        abort_unless($this->actor?->can('viewAny', Book::class), 403);
        $titles = $this->filters['inventoryView'] === 'Titles';
        $deleted = EmployeeRoleService::isAdmin($this->actor) && $this->filters['activeTab'] === 'Deleted';
        $query = $this->buildQuery()->withoutEagerLoads()->with([
            'condition', 'bookDetail' => fn ($q) => $q->withTrashed()->withCount([
                'books' => fn ($copies) => $deleted ? $copies->onlyTrashed() : $copies,
            ]), 'bookDetail.bookData' => fn ($q) => $q->withTrashed(),
        ]);

        return ['Catalog' => (function () use ($query, $titles) {
            yield $titles ? ['Title', 'ISBN', 'Copies'] : ['Title', 'ISBN', 'Accession number', 'Code', 'Location', 'Condition', 'Status'];
            foreach ($query->lazy(200) as $book) {
                yield $titles
                    ? [$book->bookDetail?->bookData?->book_title, $book->bookDetail?->isbn, $book->bookDetail?->books_count ?? 0]
                    : [$book->bookDetail?->bookData?->book_title, $book->bookDetail?->isbn, $book->accession_number, $book->code, $book->location, $book->condition?->status, $book->status];
            }
        })()];
    }

    public function data(): array
    {
        $books = $this->buildQuery()->paginate($this->filters['perPage']);

        // Fetch counts for the selected catalog type, excluding soft-deleted records.
        $catalogKindFilter = function ($detail) {
            $detail->whereHas('bookData');
            $this->applyCatalogType($detail);
        };
        $titleQuery = BookDetail::whereHas('bookData')->whereHas('books');
        $this->applyCatalogType($titleQuery);
        $totalTitles = $titleQuery->count();
        $activeCopies = Book::whereHas('bookDetail', $catalogKindFilter);
        $counts = $activeCopies->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as available, SUM(CASE WHEN status = 'borrowed' THEN 1 ELSE 0 END) as borrowed, SUM(CASE WHEN book_condition_id IN (4,5) OR status IN ('damaged','lost') THEN 1 ELSE 0 END) as damaged_lost")->first();
        $totalCopies = (int) $counts->total;
        $availableCopies = (int) $counts->available;
        $borrowedCopies = (int) $counts->borrowed;
        $damagedLostCopies = (int) $counts->damaged_lost;
        $deletedCopies = EmployeeRoleService::isAdmin($this->actor)
            ? Book::onlyTrashed()->whereHas('bookDetail', function ($detail) use ($catalogKindFilter) {
                $detail->withTrashed();
                $catalogKindFilter($detail);
            })->count()
            : 0;

        // Conditions & Distinct Locations for Filter Dropdown
        $conditions = BookCondition::all();
        $locations = Book::whereNotNull('location')->where('location', '!=', '')->distinct()->pluck('location')->sort()->values();

        // Viewing Book object if details modal is open
        $viewingBook = $this->filters['viewingBookId'] ? Book::query()->when($this->actor->isAdmin(), fn ($q) => $q->withTrashed())->with(['condition', 'bookDetail.bookData.authors', 'bookDetail.publisher'])->find($this->filters['viewingBookId']) : null;

        return [
            'books' => $books,
            'totalTitles' => $totalTitles,
            'totalCopies' => $totalCopies,
            'availableCopies' => $availableCopies,
            'borrowedCopies' => $borrowedCopies,
            'damagedLostCopies' => $damagedLostCopies,
            'deletedCopies' => $deletedCopies,
            'conditions' => $conditions,
            'locations' => $locations,
            'viewingBook' => $viewingBook,
        ];
    }

    public function pageIds(): array
    {
        return $this->buildQuery()->withoutEagerLoads()->paginate($this->filters['perPage'])->getCollection()->modelKeys();
    }
}
