<?php

namespace App\Livewire\Components\Dashboard;

use App\Queries\DashboardSummaryQuery;
use Livewire\Component;

class LiveKpis extends Component
{
    public function render()
    {
        $totals = app(DashboardSummaryQuery::class)->forActor(auth()->user());
        $format = fn ($value) => $value === null ? '—' : number_format($value);
        $metrics = [
            'totalStudents' => ['value' => $format($totals['students']), 'change' => $format($totals['newStudents']), 'subtext' => 'added students this month', 'isPositive' => true],
            'totalBooks' => ['value' => $format($totals['copies']), 'change' => $format($totals['newCopies']), 'subtext' => 'added books this month', 'isPositive' => true],
            'dueBooksToday' => ['value' => $format($totals['dueToday']), 'change' => $format($totals['returnedToday']), 'subtext' => 'returned today', 'isPositive' => true, 'alert' => $totals['dueToday'] > 0],
            'bookReservedToday' => ['value' => $format($totals['reservationsToday']), 'change' => $format($totals['pendingReservations']), 'subtext' => 'pending reservations', 'isPositive' => true],
        ];

        return view('livewire.components.dashboard.live-kpis', compact('metrics'));
    }
}
