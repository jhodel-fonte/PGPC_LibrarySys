<?php

namespace App\Livewire\Pages\Student;

use App\Models\BorrowingTransaction;
use App\Models\Fine;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'Borrow'])]
class Borrow extends Component
{
    use WithPagination;

    public string $search = '';
    public string $activeTab = 'active'; // 'active', 'history', 'fines'

    public function updatedSearch(): void
    {
        $this->resetPage('active_page');
        $this->resetPage('history_page');
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
    }

    public function render()
    {
        return view('livewire.pages.student.borrow', app(\App\Queries\StudentCirculation::class)->forStudent(Auth::user(), $this->search));
    }
}
