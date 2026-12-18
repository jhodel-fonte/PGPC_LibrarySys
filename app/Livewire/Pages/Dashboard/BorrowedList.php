<?php

namespace App\Livewire\Pages\Dashboard;

use App\Queries\BorrowedListQuery;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', [
    'title' => 'Circulation Desk',
    'subpage' => 'Active Borrowers',
    'activepageRoute' => 'admin.circulation-desk.index',
])]
class BorrowedList extends Component
{
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'tab')]
    public string $activeTab = 'all'; // 'active', 'overdue', 'returned', 'all'

    #[Url(as: 'book')]
    public string $bookDetailId = '';

    // Applied Filters
    public string $filterProgram = '';

    public string $filterYearLevel = '';

    // Staged Dropdown Filters
    public string $tempFilterProgram = '';

    public string $tempFilterYearLevel = '';

    public array $sort = [
        'column' => 'borrowed_date',
        'direction' => 'desc',
    ];

    public int $perPage = 10;

    public function getHeadersProperty(): array
    {
        return [
            ['index' => 'student', 'label' => 'Borrower / Student', 'sortable' => true],
            ['index' => 'book', 'label' => 'Book', 'sortable' => true],
            ['index' => 'borrowed_date', 'label' => 'Borrowed Date', 'sortable' => true],
            ['index' => 'due_date', 'label' => 'Due Date', 'sortable' => true],
            ['index' => 'status', 'label' => 'Status', 'sortable' => true],
            ['index' => 'actions', 'label' => 'Actions', 'sortable' => false, 'align' => 'right'],
        ];
    }

    public function sortBy(string $column): void
    {
        if ($this->sort['column'] === $column) {
            $this->sort['direction'] = $this->sort['direction'] === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort['column'] = $column;
            $this->sort['direction'] = 'asc';
        }
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function applyFilters(): void
    {
        $this->filterProgram = $this->tempFilterProgram;
        $this->filterYearLevel = $this->tempFilterYearLevel;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->filterProgram = '';
        $this->filterYearLevel = '';
        $this->tempFilterProgram = '';
        $this->tempFilterYearLevel = '';
        $this->resetPage();
    }

    public function resetSearch(): void
    {
        $this->search = '';
        $this->resetPage();
    }

    public function resetAllFilters(): void
    {
        $this->search = '';
        $this->clearFilters();
    }

    public function getActiveFilterCountProperty(): int
    {
        $count = 0;
        if (! empty($this->filterProgram)) {
            $count++;
        }
        if (! empty($this->filterYearLevel)) {
            $count++;
        }

        return $count;
    }

    public function render()
    {
        return view('livewire.pages.dashboard.borrowed-list', $this->readQuery()->data());
    }

    private function readQuery(): BorrowedListQuery
    {
        return new BorrowedListQuery(auth()->user(), $this->only(['search', 'activeTab', 'bookDetailId', 'filterProgram', 'filterYearLevel', 'sort', 'perPage']));
    }
}
