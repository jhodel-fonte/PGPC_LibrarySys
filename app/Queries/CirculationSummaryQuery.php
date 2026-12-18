<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use App\Services\EmployeeRoleService;

class CirculationSummaryQuery
{
    public function forActor(?Account $actor): array
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageCirculation($actor), 403);
        $start = now('Asia/Manila')->startOfDay()->setTimezone(config('app.timezone'));
        $end = now('Asia/Manila')->startOfDay()->addDay()->setTimezone(config('app.timezone'));
        $loans = BorrowingTransaction::whereNull('return_date')->whereNull('lost_at')
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN due_date >= ? AND due_date < ? THEN 1 ELSE 0 END) as due_today', [$start, $end])->first();

        return ['reservedCount' => BookReservation::whereIn('reservation_status_id', [1, 2])->count(), 'borrowedCount' => (int) $loans->total,
            'dueTodayCount' => (int) $loans->due_today, 'unpaidFinesCount' => EmployeeRoleService::canManageFines($actor) ? Fine::where('fine_status', 'unpaid')->count() : null];
    }
}
