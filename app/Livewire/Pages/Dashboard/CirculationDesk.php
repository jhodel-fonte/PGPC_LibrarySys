<?php

namespace App\Livewire\Pages\Dashboard;

use App\Queries\CirculationSummaryQuery;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'Circulation Desk'])]
class CirculationDesk extends Component
{
    public function render()
    {
        return view('livewire.pages.dashboard.circulation-desk', app(CirculationSummaryQuery::class)->forActor(auth()->user()));
    }
}
