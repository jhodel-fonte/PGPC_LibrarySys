<?php

namespace App\Livewire\Components\Widgets;

use App\Queries\TopSearchQuery;
use App\Services\EmployeeRoleService;
use Livewire\Component;

class TopSearchbar extends Component
{
    public string $query = '';

    public function updatedQuery(): void
    {
        // State updates trigger component re-render
    }

    public function clearQuery(): void
    {
        $this->query = '';
    }

    public function performSearch()
    {
        $q = trim($this->query);
        if ($q === '') {
            return;
        }

        $isStaff = EmployeeRoleService::isStaff();
        $canViewBooks = $isStaff ? EmployeeRoleService::can(['manage_catalog', 'view_catalog']) : true;
        $canViewStudents = $isStaff ? EmployeeRoleService::can(['manage_users', 'view_students']) : false;
        $routePrefix = EmployeeRoleService::getRoutePrefix();

        if ($isStaff) {
            if ($canViewBooks) {
                return $this->redirect(route($routePrefix.'book-management.index', ['search' => $q]), navigate: true);
            }
            if ($canViewStudents) {
                return $this->redirect(route($routePrefix.'user-management'), navigate: true);
            }
        }

        return $this->redirect(route('opac.index', ['search' => $q]), navigate: true);
    }

    public function render()
    {
        return view('livewire.components.widgets.top-searchbar', app(TopSearchQuery::class)->search(auth()->user(), $this->query));
    }
}
