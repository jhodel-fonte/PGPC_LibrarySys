<?php

namespace App\Livewire\Pages\Dashboard;

use App\Queries\HistoricalBorrowingQuery;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'Historical Borrowing Log', 'activepageRoute' => 'admin.circulation-desk.index'])]
class HistoricalBorrowingLogs extends Component
{
    use WithPagination;

    public string $search = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        return view('livewire.pages.dashboard.historical-borrowing-logs', $this->readQuery()->data());
    }

    private function readQuery(): HistoricalBorrowingQuery
    {
        return new HistoricalBorrowingQuery(auth()->user(), $this->only(['search']));
    }
}
