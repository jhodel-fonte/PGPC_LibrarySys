<?php

namespace App\Livewire\Pages\Dashboard;

use App\Services\EmployeeRoleService;
use App\Services\LibrarySettings;
use App\Services\LibrarySettingsEditor;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'System Settings'])]
class Settings extends Component
{
    public array $values = [];

    #[Locked]
    public array $originalValues = [];

    private const KEYS = [
        'loan_limit' => 'library_config.max_loan_limit',
        'loan_period' => 'library_config.loan_period',
        'pickup_days' => 'reservation.max_pickup_days',
        'auto_approve' => 'reservation.auto_approve',
        'approval_delay' => 'reservation.auto_approve_delay_minutes',
        'reminder_days' => 'notifications.due_reminder_days',
    ];

    public function mount(): void
    {
        abort_unless(EmployeeRoleService::canManageSettings(), 403);
        $this->loadValues();
    }

    private function loadValues(): void
    {
        foreach (self::KEYS as $field => $key) {
            $this->values[$field] = LibrarySettings::get($key);
        }
        $this->originalValues = $this->values;
    }

    public function save(): void
    {
        abort_unless(EmployeeRoleService::canManageSettings(), 403);
        $validated = $this->validate([
            'values.loan_limit' => 'required|integer|min:1|max:50',
            'values.loan_period' => 'required|integer|min:1|max:365',
            'values.pickup_days' => 'required|integer|min:1|max:365',
            'values.auto_approve' => 'required|boolean',
            'values.approval_delay' => 'required|integer|min:0|max:10080',
            'values.reminder_days' => 'required|integer|min:1|max:365',
        ]);

        $changed = array_filter($validated['values'], fn ($value, $field) => (string) $value !== (string) ($this->originalValues[$field] ?? ''), ARRAY_FILTER_USE_BOTH);
        app(LibrarySettingsEditor::class)->save(auth()->user(), $changed);
        $this->loadValues();
        $this->dispatch('toast', message: 'Settings saved.', type: 'success');
    }

    public function resetSetting(string $field): void
    {
        abort_unless(EmployeeRoleService::canManageSettings(), 403);
        abort_unless(isset(self::KEYS[$field]), 404);
        app(LibrarySettingsEditor::class)->reset(auth()->user(), $field);
        $this->values[$field] = config('settings.'.self::KEYS[$field]);
        $this->originalValues[$field] = $this->values[$field];
        $this->resetErrorBag('values.'.$field);
        $this->dispatch('toast', message: 'Setting reset to its default.', type: 'success');
    }

    public function render()
    {
        return view('livewire.pages.dashboard.settings');
    }
}
