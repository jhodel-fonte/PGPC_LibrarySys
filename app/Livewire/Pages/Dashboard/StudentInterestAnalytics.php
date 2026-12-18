<?php

namespace App\Livewire\Pages\Dashboard;

use App\Queries\StudentInterestQuery;
use App\Services\EmployeeRoleService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'AI Analytics', 'subpage' => 'Student interests'])]
class StudentInterestAnalytics extends Component
{
    public function mount(): void
    {
        abort_unless(EmployeeRoleService::canViewReports(), 403);
    }

    public function render()
    {
        return view('livewire.pages.dashboard.student-interest-analytics', $this->readQuery()->data());
    }

    private function readQuery(): StudentInterestQuery
    {
        return new StudentInterestQuery(auth()->user(), $this->only([]));
    }
}
