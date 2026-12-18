<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookReservation;
use App\Models\BorrowingTransaction;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use Carbon\CarbonImmutable;

class DashboardSummaryQuery
{
    public function attentionForActor(?Account $actor): array
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::isStaff($actor), 403);
        if (! EmployeeRoleService::canManageCirculation($actor)) {
            return ['overdue' => null, 'pendingReservations' => null];
        }

        return ['overdue' => BorrowingTransaction::whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', now())->count(),
            'pendingReservations' => BookReservation::where('reservation_status_id', 1)->count()];
    }

    /** Counts are physical copies/students, not distinct titles or approved accounts. */
    public function forActor(?Account $actor): array
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::isStaff($actor), 403);
        $now = CarbonImmutable::now('Asia/Manila');
        $zone = config('app.timezone', 'UTC');
        $from = $now->startOfDay()->setTimezone($zone);
        $to = $now->addDay()->startOfDay()->setTimezone($zone);
        $month = $now->startOfMonth()->setTimezone($zone);
        $nextMonth = $now->addMonthNoOverflow()->startOfMonth()->setTimezone($zone);
        $result = array_fill_keys(['students', 'newStudents', 'copies', 'newCopies', 'dueToday', 'returnedToday', 'reservationsToday', 'pendingReservations', 'overdue'], null);

        if (EmployeeRoleService::canViewStudents($actor)) {
            $counts = Student::selectRaw('COUNT(*) AS total, SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS added', [$month, $nextMonth])->first();
            $result['students'] = (int) $counts->total;
            $result['newStudents'] = (int) $counts->added;
        }
        if ($actor->can('viewAny', Book::class)) {
            $counts = Book::selectRaw('COUNT(*) AS total, SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS added', [$month, $nextMonth])->first();
            $result['copies'] = (int) $counts->total;
            $result['newCopies'] = (int) $counts->added;
        }
        if (EmployeeRoleService::canManageCirculation($actor)) {
            $counts = BorrowingTransaction::where(fn ($q) => $q
                ->where(fn ($active) => $active->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', $to))
                ->orWhere(fn ($returned) => $returned->where('return_date', '>=', $from)->where('return_date', '<', $to)))
                ->selectRaw(
                    'SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date >= ? AND due_date < ? THEN 1 ELSE 0 END) AS due_today, '.
                    'SUM(CASE WHEN return_date >= ? AND return_date < ? THEN 1 ELSE 0 END) AS returned_today, '.
                    'SUM(CASE WHEN return_date IS NULL AND lost_at IS NULL AND due_date < ? THEN 1 ELSE 0 END) AS overdue',
                    [$from, $to, $from, $to, $now->setTimezone($zone)]
                )->first();
            $reservations = BookReservation::where(fn ($q) => $q->where('reservation_status_id', 1)
                ->orWhere(fn ($created) => $created->where('created_at', '>=', $from)->where('created_at', '<', $to)))
                ->selectRaw(
                    'SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS created_today, '.
                    'SUM(CASE WHEN reservation_status_id = 1 THEN 1 ELSE 0 END) AS pending', [$from, $to]
                )->first();
            $result['dueToday'] = (int) $counts->due_today;
            $result['returnedToday'] = (int) $counts->returned_today;
            $result['overdue'] = (int) $counts->overdue;
            $result['reservationsToday'] = (int) $reservations->created_today;
            $result['pendingReservations'] = (int) $reservations->pending;
        }

        return $result;
    }
}
