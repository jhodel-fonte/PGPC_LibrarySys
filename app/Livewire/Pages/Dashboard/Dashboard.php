<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Book;
use App\Queries\DashboardReadQuery;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'Dashboard'])]
class Dashboard extends Component
{
    public string $trendsFilter = '7_days';

    public string $categoryFilter = 'all_time';

    public string $activityFilter = 'this_year';

    /**
     * Compute real borrowing and returning trends based on the selected filter.
     */

    /**
     * Compute most borrowed book categories for the donut chart.
     */

    /**
     * Compute monthly borrowed and returned activity for the grouped bar chart.
     */

    /**
     * Top-level KPI metrics for data cards.
     */
    public function render()
    {
        $data = (new DashboardReadQuery(auth()->user(), $this->only(['trendsFilter', 'categoryFilter', 'activityFilter'])))->data();

        return view('livewire.pages.dashboard.index', $data);
    }
}
