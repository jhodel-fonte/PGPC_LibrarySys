<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookData;
use App\Models\BorrowingTransaction;
use App\Services\EmployeeRoleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardReadQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::isStaff($actor), 403);
        $defaults = [
            'trendsFilter' => '7_days',
            'categoryFilter' => 'all_time',
            'activityFilter' => 'this_year',
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    protected function getBorrowingTrendsData(): array
    {
        $now = Carbon::now('Asia/Manila');

        if ($this->filters['trendsFilter'] === 'this_month') {
            $daysCount = max(1, (int) $now->day);
            $startDate = (clone $now)->startOfMonth()->startOfDay();
            $endDate = (clone $now)->endOfDay();

            $trendDates = [];
            $datesList = [];
            for ($d = 1; $d <= $daysCount; $d++) {
                $dt = (clone $now)->startOfMonth()->addDays($d - 1);
                $datesList[] = $dt->toDateString();
                $trendDates[] = $dt->format('M j');
            }
        } elseif ($this->filters['trendsFilter'] === '30_days') {
            $daysCount = 30;
            $startDate = (clone $now)->subDays($daysCount - 1)->startOfDay();
            $endDate = (clone $now)->endOfDay();

            $trendDates = [];
            $datesList = [];
            for ($i = $daysCount - 1; $i >= 0; $i--) {
                $dt = (clone $now)->subDays($i);
                $datesList[] = $dt->toDateString();
                $trendDates[] = $dt->format('M j');
            }
        } else { // '7_days'
            $daysCount = 7;
            $startDate = (clone $now)->subDays($daysCount - 1)->startOfDay();
            $endDate = (clone $now)->endOfDay();

            $trendDates = [];
            $datesList = [];
            for ($i = $daysCount - 1; $i >= 0; $i--) {
                $dt = (clone $now)->subDays($i);
                $datesList[] = $dt->toDateString();
                $trendDates[] = $dt->format('M j');
            }
        }

        // Aggregate actual borrowed counts in 1 fast query
        $borrowedMap = BorrowingTransaction::where('issued_date', '>=', $startDate->copy()->utc())->where('issued_date', '<', $endDate->copy()->addDay()->startOfDay()->utc())
            ->selectRaw($this->localDateSql('issued_date').' as dt, COUNT(*) as total')
            ->groupByRaw($this->localDateSql('issued_date'))
            ->pluck('total', 'dt')
            ->toArray();

        // Aggregate actual returned counts in 1 fast query
        $returnedMap = BorrowingTransaction::where('return_date', '>=', $startDate->copy()->utc())->where('return_date', '<', $endDate->copy()->addDay()->startOfDay()->utc())
            ->selectRaw($this->localDateSql('return_date').' as dt, COUNT(*) as total')
            ->groupByRaw($this->localDateSql('return_date'))
            ->pluck('total', 'dt')
            ->toArray();

        $borrowedTrend = [];
        $returnedTrend = [];
        $hasAnyData = false;

        foreach ($datesList as $dateStr) {
            $b = (int) ($borrowedMap[$dateStr] ?? 0);
            $r = (int) ($returnedMap[$dateStr] ?? 0);
            if ($b > 0 || $r > 0) {
                $hasAnyData = true;
            }
            $borrowedTrend[] = $b;
            $returnedTrend[] = $r;
        }

        return [
            'series' => [
                ['name' => 'Borrowed', 'data' => $borrowedTrend],
                ['name' => 'Returned', 'data' => $returnedTrend],
            ],
            'labels' => $trendDates,
        ];
    }

    protected function getCategoryDonutData(): array
    {
        $now = Carbon::now('Asia/Manila');
        $query = DB::table('borrowing_transactions')
            ->join('books', 'borrowing_transactions.book_id', '=', 'books.id')
            ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
            ->join('book_datas', 'book_details.book_data_id', '=', 'book_datas.id')
            ->leftJoinSub(DB::table('book_data_category')->selectRaw('book_data_id, MIN(category_id) as category_id')->groupBy('book_data_id'), 'category_assignment', 'book_datas.id', '=', 'category_assignment.book_data_id')
            ->leftJoin('categories', 'category_assignment.category_id', '=', 'categories.id')
            ->selectRaw("COALESCE(categories.name, 'Uncategorized') as name, COUNT(*) as total")
            ->groupByRaw("COALESCE(categories.name, 'Uncategorized')")
            ->orderByDesc('total');

        if (in_array($this->filters['categoryFilter'], ['this_month', 'this_year'], true)) {
            $start = $this->filters['categoryFilter'] === 'this_month' ? $now->copy()->startOfMonth() : $now->copy()->startOfYear();
            $end = $this->filters['categoryFilter'] === 'this_month' ? $start->copy()->addMonth() : $start->copy()->addYear();
            $query->where('borrowing_transactions.issued_date', '>=', $start->utc())->where('borrowing_transactions.issued_date', '<', $end->utc());
        }

        $categoryData = $query->get();

        if ($categoryData->isNotEmpty()) {
            if ($categoryData->count() > 5) {
                $top = $categoryData->slice(0, 5);
                $othersCount = (int) $categoryData->slice(5)->sum('total');

                $labels = $top->pluck('name')->toArray();
                $series = $top->pluck('total')->map(fn ($v) => (int) $v)->toArray();

                if ($othersCount > 0) {
                    $labels[] = 'Others';
                    $series[] = $othersCount;
                }
            } else {
                $labels = $categoryData->pluck('name')->toArray();
                $series = $categoryData->pluck('total')->map(fn ($v) => (int) $v)->toArray();
            }

            $total = array_sum($series);
        } else {
            $labels = [];
            $series = [];
            $total = 0;
        }

        return [
            'labels' => $labels,
            'series' => $series,
            'total' => $total,
        ];
    }

    public function data(): array
    {
        if (! EmployeeRoleService::canManageCirculation($this->actor)) {
            return ['canViewCirculation' => false, 'currentBorrowers' => collect(), 'mostBorrowedTitles' => collect(), 'borrowingTrendsSeries' => [], 'borrowingTrendsLabels' => [], 'categoryDonutSeries' => [], 'categoryDonutLabels' => [], 'categoryDonutTotal' => null];
        }
        $trendsData = $this->getBorrowingTrendsData();
        $categoryData = $this->getCategoryDonutData();

        // Top Borrowed Book Titles
        $topBorrowings = DB::table('borrowing_transactions')
            ->join('books', 'borrowing_transactions.book_id', '=', 'books.id')
            ->join('book_details', 'books.book_detail_id', '=', 'book_details.id')
            ->select('book_details.book_data_id', DB::raw('COUNT(*) as borrows'))
            ->groupBy('book_details.book_data_id')
            ->orderByDesc('borrows')
            ->limit(5)
            ->get();

        $bookDataById = BookData::with(['bookDetails.books'])->whereIn('id', $topBorrowings->pluck('book_data_id'))->get()->keyBy('id');
        $mostBorrowedTitles = collect();
        foreach ($topBorrowings as $row) {
            $bookData = $bookDataById->get($row->book_data_id);
            if ($bookData) {
                $bookData->borrowing_transactions_count = $row->borrows;
                $mostBorrowedTitles->push($bookData);
            }
        }

        return [
            'canViewCirculation' => true,
            'currentBorrowers' => BorrowingTransaction::with(['student.account', 'book.bookDetail.bookData'])
                ->whereNull('return_date')->whereNull('lost_at')
                ->orderBy('issued_date', 'desc')
                ->take(7)
                ->get(),
            'mostBorrowedTitles' => $mostBorrowedTitles,
            'borrowingTrendsSeries' => $trendsData['series'],
            'borrowingTrendsLabels' => $trendsData['labels'],
            'categoryDonutSeries' => $categoryData['series'],
            'categoryDonutLabels' => $categoryData['labels'],
            'categoryDonutTotal' => $categoryData['total'],
        ];
    }

    private function localDateSql(string $column): string
    {
        // Loan timestamps are stored as UTC timestamps without time zone.
        return DB::getDriverName() === 'pgsql'
            ? "DATE(($column AT TIME ZONE 'UTC') AT TIME ZONE 'Asia/Manila')"
            : "DATE($column, '+8 hours')";
    }
}
