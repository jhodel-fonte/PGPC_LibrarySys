<?php

namespace App\Livewire\Components\Usermanager;

use App\Jobs\ExportSpreadsheet;
use App\Queries\AccountProfiles;
use App\Queries\StudentListQuery;
use App\Services\AccountLifecycleBatch;
use App\Services\AccountManagement;
use App\Services\EmployeeRoleService;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class StudentTable extends Component
{
    use WithPagination;

    private const SORTABLE_COLUMNS = ['id', 'student', 'id_number', 'program', 'status', 'last_login'];

    public string $search = '';

    public string $activeTab = 'ALL'; // 'ALL', 'Active', 'Inactive', 'Suspended', 'Deleted' (Superadmin only)

    public int $perPage = 10;

    // Multi-Selection (Bulk Actions)
    public array $selectedStudents = [];

    public bool $selectAll = false;

    // Applied filters
    public string $filterStatus = '';

    public string $filterProgram = '';

    public string $filterYearLevel = '';

    // Staged temporary filters inside dropdown
    public string $tempFilterStatus = '';

    public string $tempFilterProgram = '';

    public string $tempFilterYearLevel = '';

    public array $sort = [
        'column' => 'id',
        'direction' => 'desc',
    ];

    // Single delete modal
    public bool $showDeleteModal = false;

    public ?int $selectedStudentAccountId = null;

    public string $selectedStudentName = '';

    public string $selectedStudentSchoolId = '';

    public int $selectedStudentActiveLoans = 0;

    public function getHeadersProperty(): array
    {
        return [
            ['index' => 'student', 'label' => 'Student', 'sortable' => true],
            ['index' => 'id_number', 'label' => 'Student ID', 'sortable' => true],
            ['index' => 'program', 'label' => 'Program & Year', 'sortable' => true],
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

        if (($this->sort['column'] ?? null) === $column) {
            $this->sort['direction'] = ($this->sort['direction'] ?? null) === 'asc' ? 'desc' : 'asc';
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
            $currentPageIds = $this->getCurrentPageStudentIds();
            $this->selectedStudents = array_map('strval', $currentPageIds);
        } else {
            $this->selectedStudents = [];
        }
    }

    public function clearSelection(): void
    {
        $this->selectedStudents = [];
        $this->selectAll = false;
    }

    public function applyFilters(): void
    {
        $this->filterStatus = $this->tempFilterStatus;
        $this->filterProgram = $this->tempFilterProgram;
        $this->filterYearLevel = $this->tempFilterYearLevel;
        $this->resetPage();
        $this->clearSelection();
    }

    public function clearFilters(): void
    {
        $this->tempFilterStatus = '';
        $this->tempFilterProgram = '';
        $this->tempFilterYearLevel = '';
        $this->filterStatus = '';
        $this->filterProgram = '';
        $this->filterYearLevel = '';
        $this->resetPage();
        $this->clearSelection();
    }

    public function getActiveFilterCountProperty(): int
    {
        $count = 0;
        if (! empty($this->filterStatus)) {
            $count++;
        }
        if (! empty($this->filterProgram)) {
            $count++;
        }
        if (! empty($this->filterYearLevel)) {
            $count++;
        }

        return $count;
    }

    public function confirmDelete(int $accountId): void
    {
        $account = app(AccountProfiles::class)->lifecycle(auth()->user(), $accountId, 'student');
        if (! $account) {
            return;
        }

        $student = $account->student;
        $this->selectedStudentAccountId = $account->id;
        $this->selectedStudentName = $student ? trim("{$student->first_name} {$student->last_name}") : $account->username;
        $this->selectedStudentSchoolId = $student?->school_id_number ?? '—';
        $this->selectedStudentActiveLoans = $student
            ? $student->active_loans_count
            : 0;
        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->selectedStudentAccountId = null;
        $this->selectedStudentName = '';
        $this->selectedStudentSchoolId = '';
        $this->selectedStudentActiveLoans = 0;
    }

    public function deleteStudent(?int $accountId = null): void
    {
        $targetId = $accountId ?? $this->selectedStudentAccountId;
        if (! $targetId) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canDeleteStudent(auth()->user())) {
            abort(403, 'Unauthorized action. You do not have permission to delete student accounts.');
        }

        $user = app(AccountProfiles::class)->lifecycle(auth()->user(), $targetId, 'student');
        if (! $user) {
            $this->dispatch('toast', message: 'Student account not found.', type: 'error');
            $this->closeDeleteModal();

            return;
        }

        if (auth()->check() && auth()->id() === $user->id) {
            $this->dispatch('toast', message: 'You cannot delete your own account.', type: 'error');
            $this->closeDeleteModal();

            return;
        }

        $student = $user->student;
        $activeLoans = $student ? $student->active_loans_count : 0;
        if ($activeLoans > 0) {
            $this->dispatch('toast', message: 'Cannot delete student with active borrowed books. Please return all borrowed items first.', type: 'error');
            $this->closeDeleteModal();

            return;
        }

        $name = $student ? trim("{$student->first_name} {$student->last_name}") : $user->username;

        try {
            app(AccountManagement::class)->delete(auth()->user(), (int) $user->id);
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->closeDeleteModal();
        $this->clearSelection();

        $this->dispatch('toast', [
            'message' => "Student account for {$name} has been deleted.",
            'type' => 'warning',
            'undoEvent' => 'restore-student-account',
            'undoPayload' => ['id' => $user->id],
            'duration' => 10000,
        ]);
    }

    #[On('restore-student-account')]
    public function restoreStudent($id = null): void
    {
        $targetId = is_array($id) ? ($id['id'] ?? $id['userId'] ?? null) : $id;
        if (! $targetId) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canEditStudent(auth()->user()) && ! EmployeeRoleService::canDeleteStudent(auth()->user())) {
            $this->dispatch('toast', message: 'Unauthorized action to restore student account.', type: 'error');

            return;
        }

        $user = app(AccountProfiles::class)->lifecycle(auth()->user(), $targetId, 'student', 'restore');
        if (! $user) {
            return;
        }

        app(AccountManagement::class)->restore(auth()->user(), (int) $user->id);

        $name = $user->student ? trim("{$user->student->first_name} {$user->student->last_name}") : $user->username;
        $this->dispatch('toast', message: "Student account for {$name} was restored successfully.", type: 'success');
        $this->clearSelection();
    }

    public function bulkDelete(): void
    {
        if (empty($this->selectedStudents)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canDeleteStudent(auth()->user())) {
            abort(403, 'Unauthorized action. You do not have permission to delete student accounts.');
        }

        $deletedIds = app(AccountLifecycleBatch::class)->apply(auth()->user(), $this->selectedStudents, 'student');
        $deletedCount = count($deletedIds);

        $skipped = count($this->selectedStudents) - $deletedCount;
        if ($deletedCount > 0) {
            $msg = "Deleted {$deletedCount} student account(s).";
            if ($skipped > 0) {
                $msg .= " ({$skipped} student(s) with active loans were skipped)";
            }

            $this->dispatch('toast', [
                'message' => $msg,
                'type' => 'warning',
                'undoEvent' => 'restore-student-accounts',
                'undoPayload' => ['ids' => $deletedIds],
                'duration' => 10000,
            ]);
        } else {
            $this->dispatch('toast', message: 'No selected students could be deleted (they may have active borrowed books).', type: 'error');
        }

        $this->clearSelection();
    }

    public function bulkRestore(): void
    {
        if (empty($this->selectedStudents)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canEditStudent(auth()->user()) && ! EmployeeRoleService::canDeleteStudent(auth()->user())) {
            $this->dispatch('toast', message: 'Unauthorized action to restore student accounts.', type: 'error');

            return;
        }

        $this->restoreStudentAccounts($this->selectedStudents);
        $this->clearSelection();
    }

    #[On('restore-student-accounts')]
    public function restoreStudentAccounts($ids = null): void
    {
        $targetIds = is_array($ids) && isset($ids['ids']) ? $ids['ids'] : (array) $ids;
        if (empty($targetIds)) {
            return;
        }

        if (auth()->check() && ! EmployeeRoleService::canEditStudent(auth()->user()) && ! EmployeeRoleService::canDeleteStudent(auth()->user())) {
            $this->dispatch('toast', message: 'Unauthorized action to restore student accounts.', type: 'error');

            return;
        }

        $restoredCount = count(app(AccountLifecycleBatch::class)->apply(auth()->user(), $targetIds, 'student', true));

        if ($restoredCount > 0) {
            $this->dispatch('toast', message: "Restored {$restoredCount} student account(s) successfully.", type: 'success');
        }
    }

    public function exportExcel(): void
    {
        abort_unless(EmployeeRoleService::canViewStudents(), 403);
        ExportSpreadsheet::queueFor(auth()->user(), 'students', ['search' => $this->search, 'activeTab' => $this->activeTab, 'sort' => $this->sort, 'filterStatus' => $this->filterStatus, 'filterProgram' => $this->filterProgram, 'filterYearLevel' => $this->filterYearLevel]);
        $this->dispatch('export-queued');
        $this->dispatch('notifications-updated');
        $this->dispatch('toast', message: 'Excel export queued. Track it in notifications.', type: 'success');
    }

    public function exportSheets(): array
    {
        return $this->readQuery()->exportSheets();
    }

    protected function getCurrentPageStudentIds(): array
    {
        return $this->readQuery()->pageIds();
    }

    public function render()
    {
        return view('livewire.components.usermanager.student-table', $this->readQuery()->data());
    }

    private function readQuery(): StudentListQuery
    {
        return new StudentListQuery(auth()->user(), $this->only(['search', 'activeTab', 'perPage', 'sort', 'filterStatus', 'filterProgram', 'filterYearLevel']));
    }
}
