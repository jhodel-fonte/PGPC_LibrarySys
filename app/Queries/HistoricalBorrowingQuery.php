<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\EmployeeRoleService;
use Illuminate\Support\Facades\DB;

class HistoricalBorrowingQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageCirculation($actor), 403);
        $defaults = [
            'search' => '',
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    public function data(): array
    {
        abort_unless(EmployeeRoleService::canManageCirculation($this->actor), 403);
        $logs = DB::table('historical_borrowing_logs')
            ->when(trim($this->filters['search']) !== '', fn ($query) => $query->where('accession_number', 'like', '%'.trim($this->filters['search']).'%'))
            ->orderByDesc('borrowed_date')->orderByDesc('id')->paginate(25);

        return compact('logs');
    }
}
