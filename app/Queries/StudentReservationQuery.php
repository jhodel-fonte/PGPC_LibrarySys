<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\BookDetail;
use App\Models\BookReservation;
use App\Models\Category;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

class StudentReservationQuery
{
    public function lastViewedIsbn(): ?string
    {
        return $this->actor->userHistories()->where('is_seeded', false)->whereNotNull('last_viewed_at')->orderByDesc('last_viewed_at')->orderByDesc('id')->value('isbn');
    }

    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && $actor->isStudent() && $actor->isApprovedStudent(), 403);
        $defaults = [
            'search' => '',
            'selectedCategory' => 'all',
            'perPage' => 8,
            'selectedBookDetailId' => null,
            'browseAll' => false,
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    public function recommendedBooks()
    {
        return $this->actor?->recommendation?->getActiveBooks()
            ->filter(fn ($book) => (! $book->periodicalIssue || $book->periodicalIssue->borrowable)
                && $book->books->contains(fn ($copy) => in_array($copy->status, ['available', 'borrowed', 'reserved'], true)))
            ->each(fn ($book) => $book->setRelation('books', $book->books->where('status', 'available')->values()))
            ->values() ?? collect();
    }

    public function currentStudent(): ?Student
    {
        $user = $this->actor;

        return $user?->student;
    }

    public function categories()
    {
        return Category::orderBy('name')->get();
    }

    public function activeReservationsCount(): int
    {
        $student = $this->currentStudent();
        if (! $student) {
            return 0;
        }

        return BookReservation::where('student_id', $student->id)
            ->whereIn('reservation_status_id', [1, 2])
            ->whereHas('book.bookDetail.bookData')
            ->count();
    }

    public function catalogBooks()
    {
        $query = BookDetail::query()
            ->whereNull('deleted_at')
            ->whereHas('bookData', fn ($q) => $q->whereNull('deleted_at'))
            ->whereDoesntHave('periodicalIssue', fn ($q) => $q->where('borrowable', false))
            ->with([
                'bookData.authors',
                'bookData.categories',
                'publisher',
                'books' => function ($q) {
                    $q->whereNull('deleted_at')
                        ->where('status', 'available')
                        ->whereNotIn(DB::raw('LOWER(status)'), ['disabled', 'archived']);
                },
            ])
            ->whereHas('books', function ($q) {
                $q->whereNull('deleted_at')
                    ->whereIn('status', ['available', 'borrowed', 'reserved']);
            });

        // 1. Search Query
        $term = trim($this->filters['search']);
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->whereHas('bookData', function ($b) use ($term) {
                    $b->where('book_title', 'like', "%{$term}%")
                        ->orWhere('description', 'like', "%{$term}%");
                })
                    ->orWhere('isbn', 'like', "%{$term}%")
                    ->orWhere('call_number', 'like', "%{$term}%")
                    ->orWhereHas('bookData.authors', function ($a) use ($term) {
                        $a->where('first_name', 'like', "%{$term}%")
                            ->orWhere('last_name', 'like', "%{$term}%");
                    });
            });
        }

        // 2. Category Filter
        if ($this->filters['selectedCategory'] !== 'all') {
            $catId = (int) $this->filters['selectedCategory'];
            $query->whereHas('bookData.categories', function ($c) use ($catId) {
                $c->where('categories.id', $catId);
            });
        }

        return $query->orderBy('id', 'desc')->cursorPaginate($this->filters['perPage'], ['*'], 'page');
    }

    public function selectedBookDetail(): ?BookDetail
    {
        if (! $this->filters['selectedBookDetailId']) {
            return null;
        }

        return BookDetail::with([
            'bookData.authors',
            'bookData.categories',
            'publisher',
            'books' => fn ($q) => $q->whereNull('deleted_at')
                ->where('status', 'available')
                ->whereNotIn(DB::raw('LOWER(status)'), ['disabled', 'archived']),
        ])
            ->whereNull('deleted_at')
            ->whereHas('bookData', fn ($q) => $q->whereNull('deleted_at'))
            ->whereDoesntHave('periodicalIssue', fn ($q) => $q->where('borrowable', false))
            ->find($this->filters['selectedBookDetailId']);
    }

    public function data(): array
    {
        return [
            'books' => $this->catalogBooks(),
            'recommendedBooks' => $this->recommendedBooks(),
            'categories' => $this->categories(),
            'student' => $this->currentStudent(),
            'activeCount' => $this->activeReservationsCount(),
            'waitingEntries' => DB::table('reservation_waitlist')
                ->join('book_details', 'book_details.id', '=', 'reservation_waitlist.book_detail_id')
                ->join('book_datas', 'book_datas.id', '=', 'book_details.book_data_id')
                ->where('reservation_waitlist.account_id', $this->actor->id)
                ->whereIn('reservation_waitlist.status', ['waiting', 'lost_unavailable'])
                ->select('reservation_waitlist.id', 'reservation_waitlist.status', 'book_datas.book_title')
                ->orderBy('reservation_waitlist.id')->get(),
        ];
    }
}
