<?php

namespace App\Livewire\Components\Circulation;

use App\Queries\CirculationSearchQuery;
use Livewire\Attributes\On;
use Livewire\Component;

class SearchEntityModal extends Component
{
    public $isOpen = false;

    public $searchQuery = '';

    public $activeTab = 'all'; // all, members, books

    public $results = [];

    public $memberCount = 0;

    public $bookCount = 0;

    public $reservationCount = 0;

    public $perPage = 5;

    public $service = 'check-in'; // check-in or check-out

    public function mount($service = 'check-in')
    {
        $this->service = $service;
    }

    #[On('open-search-modal')]
    public function openModal()
    {
        $this->isOpen = true;
        $this->resetSearch();
        $this->performSearch();
        $this->dispatch('search-modal-opened');
    }

    public function closeModal()
    {
        $this->isOpen = false;
        $this->resetSearch();
        $this->dispatch('search-modal-closed');
    }

    public function resetSearch()
    {
        $this->searchQuery = '';
        $this->activeTab = 'all';
        $this->results = [];
        $this->memberCount = 0;
        $this->bookCount = 0;
        $this->reservationCount = 0;
        $this->perPage = 5;
        $this->dispatch('search-completed');
    }

    public function setTab($tab)
    {
        $this->activeTab = $tab;
        $this->perPage = 5; // Reset pagination when switching tabs
        $this->performSearch();
    }

    public function updatedSearchQuery()
    {
        $this->perPage = 5; // Reset pagination when query changes
        $this->performSearch();
    }

    public function loadMore()
    {
        $this->perPage += 5; // Load 5 more records
        $this->performSearch();
    }

    public function loadInitialData(): void
    {
        $data = (new CirculationSearchQuery(auth()->user(), $this->searchQuery, $this->activeTab, $this->service, (int) $this->perPage))->data();
        foreach ($data as $field => $value) {
            $this->$field = $value;
        }
        $this->dispatch('search-completed');
    }

    public function performSearch(): void
    {
        $data = (new CirculationSearchQuery(auth()->user(), $this->searchQuery, $this->activeTab, $this->service, (int) $this->perPage))->data();
        foreach ($data as $field => $value) {
            $this->$field = $value;
        }
        $this->dispatch('search-completed');
    }

    public function selectEntity($type, $code)
    {
        $this->dispatch('set-search-value', code: $code);

        // Close the modal
        $this->closeModal();
    }

    public function render()
    {
        return view('livewire.components.circulation.search-entity-modal');
    }
}
