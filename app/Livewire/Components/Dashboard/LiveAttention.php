<?php

namespace App\Livewire\Components\Dashboard;

use App\Queries\DashboardSummaryQuery;
use Livewire\Component;

class LiveAttention extends Component
{
    public function render()
    {
        $totals = app(DashboardSummaryQuery::class)->attentionForActor(auth()->user());

        return view('livewire.components.dashboard.live-attention', [
            'overdueCount' => $totals['overdue'], 'pendingCount' => $totals['pendingReservations'],
        ]);
    }
}
