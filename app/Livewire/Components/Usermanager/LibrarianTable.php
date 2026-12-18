<?php

namespace App\Livewire\Components\Usermanager;

use App\Models\Account;
use App\Queries\AccountProfiles;
use App\Queries\LibrarianListQuery;
use App\Services\AccountLifecycleBatch;
use App\Services\AccountManagement;
use App\Services\EmployeeRoleService;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class LibrarianTable extends Component
{
    use WithPagination;

    private const SORTABLE_COLUMNS = ['id', 'staff', 'id_number', 'role', 'status', 'last_login'];

    public string $search = '';

    public string $activeTab = 'ALL'; // 'ALL', 'Head Librarian', 'Librarian', 'Deleted' (Superadmin only)

    public int $perPage = 10;

    // Multi-Selection (Bulk Actions)
    public array $selectedLibrarians = [];

    public bool $selectAll = false;

    // Applied filters
    public string $filterStatus = '';

    public string $filterRole = '';

    // Staged temporary filters inside dropdown
    public string $tempFilterStatus = '';

    public string $tempFilterRole = '';

    public array $sort = [
        'column' => 'id',
        'direction' => 'desc',
    ];

    // Modals for disable and soft-delete
    public bool $showDisableModal = false;

    public bool $showDeleteModal = false;

    public ?int $selectedLibrarianId = null;

    public string $selectedLibrarianName = '';

    public bool $selectedLibrarianHasTransactions = false;

    public function getHeadersProperty(): array
    {
        return [
            ['index' => 'staff', 'label' => 'Staff Member', 'sortable' => true],
            ['index' => 'id_number', 'label' => 'Employee ID', 'sortable' => true],
            ['index' => 'role', 'label' => 'Role', 'sortable' => true],
            ['index' => 'contact', 'label' => 'Contact Number', 'sortable' => false],
            ['index' => 'status', 'label' => 'Account Status', 'sortable' => true],
            ['index' => 'last_login', 'label' => 'Last Login', 'sortable' => true],
            ['index' => 'actions', 'label' => 'Actions', 'sortable' => false, 'align' => 'right'],
        ];
    }

    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTABLE_COLUMNS, true)) {
            return;
        }

        $currentColumn = in_array($this->sort['column'] ?? null, self::SORTABLE_COLUMNS, true) ? $this->sort['column'] : 'id';
        $currentDirection = in_array($this->sort['direction'] ?? null, ['asc', 'desc'], true) ? $this->sort['direction'] : 'desc';

        if ($currentColumn === $column) {
            $this->sort['direction'] = $currentDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort['column'] = $column;
            $this->sort['direction'] = 'asc';
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 25, 50, 100], true)) {
            $this->perPage = 10;
        }

        $this->resetPage();
        $this->clearSelection();
    }

    public function setTab(string $tab): void
    {
        if ($tab === 'Deleted' && ! EmployeeRoleService::isAdmin()) {
            $tab = 'ALL';
        }

        $this->activeTab = $tab;
        $this->resetPage();
        $this->clearSelection();
    }

    // Selection Handling
    public function updatedSelectAll($value): void
    {
        if ($value) {
            $currentPageIds = $this->getCurrentPageLibrarianIds();
            $this->selectedLibrarians = array_map('strval', $currentPageIds);
        } else {
            $this->selectedLibrarians = [];
        }
    }

    public function clearSelection(): void
    {
        $this->selectedLibrarians = [];
        $this->selectAll = false;
    }

    public function applyFilters(): void
    {
        $this->filterStatus = $this->tempFilterStatus;
        $this->filterRole = $this->tempFilterRole;
        $this->resetPage();
        $this->clearSelection();
    }

    public function clearFilters(): void
    {
        $this->tempFilterStatus = '';
        $this->tempFilterRole = '';
        $this->filterStatus = '';
        $this->filterRole = '';
        $this->resetPage();
        $this->clearSelection();
    }

    public function getActiveFilterCountProperty(): int
    {
        $count = 0;
        if (! empty($this->filterStatus)) {
            $count++;
        }
        if (! empty($this->filterRole)) {
            $count++;
        }

        return $count;
    }

    public function confirmDisable(int $id): void
    {
        $account = app(AccountProfiles::class)->lifecycle(auth()->user(), (int) $id, 'librarian', 'delete');
        if (! $account) {
            return;
        }

        $this->selectedLibrarianId = $id;
        $this->selectedLibrarianName = $account->librarian ? trim("{$account->librarian->first_name} {$account->librarian->last_name}") : $account->username;
        $this->showDisableModal = true;
    }

    public function closeDisableModal(): void
    {
        $this->showDisableModal = false;
        $this->selectedLibrarianId = null;
        $this->selectedLibrarianName = '';
    }

    public function disableLibrarian(): void
    {
        if (! $this->selectedLibrarianId) {
            return;
        }

        $user = app(AccountProfiles::class)->lifecycle(auth()->user(), (int) $this->selectedLibrarianId, 'librarian', 'delete');
        if (! $user) {
            $this->dispatch('toast', message: 'User account not found.', type: 'error');
            $this->closeDisableModal();

            return;
        }

        if (auth()->check()) {
            $authUser = auth()->user();
            if ($authUser->id === $user->id) {
                $this->dispatch('toast', message: 'You cannot disable your own account.', type: 'error');
                $this->closeDisableModal();

                return;
            }

            if (! EmployeeRoleService::canManageLibrarians($authUser)) {
                abort(403, 'Unauthorized action. You do not have permission to disable librarian accounts.');
            }
        }

        app(AccountManagement::class)->delete(auth()->user(), (int) $user->id);

        $name = $this->selectedLibrarianName;
        $userId = $user->id;
        $this->closeDisableModal();
        $this->clearSelection();
        $this->dispatch('toast', [
            'message' => "Librarian account for {$name} has been disabled (soft-deleted).",
            'type' => 'success',
            'undoEvent' => 'enable-librarian-account',
            'undoPayload' => ['id' => $userId],
            'duration' => 10000,
        ]);
    }

    #[On('enable-librarian-account')]
    #[On('restore-librarian-account')]
    public function enableLibrarian($id): void
    {
        $targetId = is_array($id) ? ($id['id'] ?? $id['userId'] ?? null) : $id;
        if (! $targetId) {
            return;
        }

        $user = app(AccountProfiles::class)->lifecycle(auth()->user(), (int) $targetId, 'librarian', 'restore');
        if (! $user) {
            $this->dispatch('toast', message: 'User account not found.', type: 'error');

            return;
        }

        if (auth()->check()) {
            $authUser = auth()->user();
            if (! EmployeeRoleService::canManageLibrarians($authUser)) {
                abort(403, 'Unauthorized action. You do not have permission to enable librarian accounts.');
            }
        }

        app(AccountManagement::class)->restore(auth()->user(), (int) $user->id);

        $name = $user->librarian ? trim("{$user->librarian->first_name} {$user->librarian->last_name}") : $user->username;
        $this->dispatch('toast', message: "Librarian account for {$name} has been restored and set to Active.", type: 'success');
        $this->clearSelection();
    }

    public function confirmDelete(int $id): void
    {
        $account = app(AccountProfiles::class)->lifecycle(auth()->user(), (int) $id, 'librarian', 'delete');
        if (! $account) {
            return;
        }

        $this->selectedLibrarianId = $id;
        $this->selectedLibrarianName = $account->librarian ? trim("{$account->librarian->first_name} {$account->librarian->last_name}") : $account->username;
        $this->selectedLibrarianHasTransactions = false;
        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->selectedLibrarianId = null;
        $this->selectedLibrarianName = '';
        $this->selectedLibrarianHasTransactions = false;
    }

    /**
     * Soft-delete the librarian account and profile (replaces permanent hard-delete).
     */
    public function deleteLibrarian(): void
    {
        if (! $this->selectedLibrarianId) {
            return;
        }

        $user = app(AccountProfiles::class)->lifecycle(auth()->user(), (int) $this->selectedLibrarianId, 'librarian', 'delete');
        if (! $user) {
            $this->dispatch('toast', message: 'User account not found.', type: 'error');
            $this->closeDeleteModal();

            return;
        }

        if (auth()->check()) {
            $authUser = auth()->user();
            if ($authUser->id === $user->id) {
                $this->dispatch('toast', message: 'You cannot delete your own account.', type: 'error');
                $this->closeDeleteModal();

                return;
            }

            if (! EmployeeRoleService::canManageLibrarians($authUser)) {
                abort(403, 'Unauthorized action. You do not have permission to delete librarian accounts.');
            }
        }

        $name = $this->selectedLibrarianName ?: ($user->librarian ? trim("{$user->librarian->first_name} {$user->librarian->last_name}") : $user->username);
        $userId = $user->id;

        app(AccountManagement::class)->delete(auth()->user(), (int) $user->id);

        $this->closeDeleteModal();
        $this->clearSelection();
        $this->dispatch('toast', [
            'message' => "Librarian account for {$name} has been deleted.",
            'type' => 'warning',
            'undoEvent' => 'enable-librarian-account',
            'undoPayload' => ['id' => $userId],
            'duration' => 10000,
        ]);
    }

    public function bulkDelete(): void
    {
        if (empty($this->selectedLibrarians)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canManageLibrarians(auth()->user())) {
            abort(403, 'Unauthorized action. You do not have permission to delete librarian accounts.');
        }

        $deletedIds = app(AccountLifecycleBatch::class)->apply(auth()->user(), $this->selectedLibrarians, 'librarian');
        $deletedCount = count($deletedIds);

        $skipped = count($this->selectedLibrarians) - $deletedCount;
        if ($deletedCount > 0) {
            $msg = "Deleted {$deletedCount} librarian account(s).";
            if ($skipped > 0) {
                $msg .= " ({$skipped} skipped)";
            }

            $this->dispatch('toast', [
                'message' => $msg,
                'type' => 'warning',
                'undoEvent' => 'restore-librarian-accounts',
                'undoPayload' => ['ids' => $deletedIds],
                'duration' => 10000,
            ]);
        } else {
            $this->dispatch('toast', message: 'No selected librarian accounts could be deleted.', type: 'error');
        }

        $this->clearSelection();
    }

    public function bulkRestore(): void
    {
        if (empty($this->selectedLibrarians)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canManageLibrarians(auth()->user())) {
            $this->dispatch('toast', message: 'Unauthorized action to restore librarian accounts.', type: 'error');

            return;
        }

        $this->restoreLibrarianAccounts($this->selectedLibrarians);
        $this->clearSelection();
    }

    #[On('restore-librarian-accounts')]
    public function restoreLibrarianAccounts($ids = null): void
    {
        $targetIds = is_array($ids) && isset($ids['ids']) ? $ids['ids'] : (array) $ids;
        if (empty($targetIds)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canManageLibrarians(auth()->user())) {
            $this->dispatch('toast', message: 'Unauthorized action to restore librarian accounts.', type: 'error');

            return;
        }

        $restoredCount = count(app(AccountLifecycleBatch::class)->apply(auth()->user(), $targetIds, 'librarian', true));

        if ($restoredCount > 0) {
            $this->dispatch('toast', message: "Restored {$restoredCount} librarian account(s) successfully.", type: 'success');
        }
    }

    protected function getCurrentPageLibrarianIds(): array
    {
        return $this->readQuery()->pageIds();
    }

    public function render()
    {
        return view('livewire.components.usermanager.librarian-table', $this->readQuery()->data());
    }

    private function readQuery(): LibrarianListQuery
    {
        return new LibrarianListQuery(auth()->user(), $this->only(['search', 'activeTab', 'perPage', 'sort', 'filterStatus', 'filterRole']));
    }
}
