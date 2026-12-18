<?php

namespace App\Livewire\Pages\Dashboard;

use App\Queries\AuditLogQuery;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'Logs'])]
class AuditLog extends Component
{
    use WithPagination;

    public string $actor = '';

    public string $action = '';

    public string $subject = '';

    public string $from = '';

    public string $to = '';

    public string $category = '';

    public string $outcome = '';

    public function updated($property): void
    {
        if (in_array($property, ['actor', 'action', 'subject', 'from', 'to', 'category', 'outcome'], true)) {
            $this->resetPage();
        }
    }

    public function render()
    {
        return view('livewire.pages.dashboard.audit-log', (new AuditLogQuery(auth()->user(), $this->only(['actor', 'action', 'subject', 'from', 'to', 'category', 'outcome'])))->data());
    }
}
