<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Account;
use App\Queries\AccountOverviewQuery;
use App\Services\AccountManagement;
use App\Services\EmployeeRoleService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'User Management', 'subpage' => 'User Details', 'activepageRoute' => 'admin.user-management'])]
class UserDetails extends Component
{
    use WithPagination;

    #[Locked]
    public int|string $id;

    public string $activeTab = 'personal'; // 'personal', 'security', 'activity'

    public string $borrowingFilter = 'all'; // 'all', 'active', 'returned', 'overdue'

    // Status management modal
    public bool $showStatusModal = false;

    public ?int $selectedStatusId = null;

    public string $statusReason = '';

    // Edit profile modal
    public bool $showEditModal = false;

    public string $editFirstName = '';

    public string $editMiddleName = '';

    public string $editLastName = '';

    public string $editEmail = '';

    public string $editContact = '';

    public string $editProgram = '';

    public string $editYearLevel = '';

    public string $editNote = '';

    public function mount($id)
    {
        $resolvedId = Account::decodeId($id);

        if (! $resolvedId) {
            abort(404, 'User account not found.');
        }

        $this->id = $resolvedId;
        $user = $this->user;

        if (! $user) {
            abort(404, 'User account not found.');
        }

        if (($user->trashed() || $user->student?->trashed() || $user->librarian?->trashed()) && ! EmployeeRoleService::isAdmin()) {
            abort(404, 'User account not found.');
        }

        // Authorization check
        $currentUser = auth()->user();
        if ($currentUser && $currentUser->role?->name !== 'Admin' && $currentUser->id !== $user->id) {
            $isLibrarian = in_array($user->role?->name, ['Librarian', 'Head Librarian'], true) || (bool) $user->librarian;
            $canView = $isLibrarian
                ? ($currentUser->hasPermission('manage_librarians') || $currentUser->hasPermission('manage_users'))
                : ($currentUser->hasPermission('view_students') || $currentUser->hasPermission('manage_users'));

            if (! $canView) {
                abort(403, 'You do not have permission to view this user account.');
            }
        }

        $this->selectedStatusId = $user->status_id;
    }

    #[Computed]
    public function user()
    {
        return $this->readQuery()->user();
    }

    #[Computed]
    public function person()
    {
        if (! $this->user) {
            return null;
        }

        return $this->user->role?->name === 'Librarian' ? $this->user->librarian : $this->user->student;
    }

    #[Computed]
    public function fullName(): string
    {
        $person = $this->person;
        if ($person) {
            $parts = array_filter([$person->first_name, $person->middle_name, $person->last_name]);

            return implode(' ', $parts);
        }

        return $this->user->username ?? 'N/A';
    }

    #[Computed]
    public function initials(): string
    {
        $name = $this->fullName;

        return collect(explode(' ', $name))
            ->map(fn ($n) => substr($n, 0, 1))
            ->take(2)
            ->join('');
    }

    #[Computed]
    public function statuses()
    {
        return $this->readQuery()->statuses();
    }

    #[Computed]
    public function borrowingStats(): array
    {
        return $this->readQuery()->borrowingStats();
    }

    #[Computed]
    public function librarianStats(): array
    {
        return $this->readQuery()->librarianStats();
    }

    #[Computed]
    public function finesStats(): array
    {
        return $this->readQuery()->finesStats();
    }

    #[Computed]
    public function borrowings()
    {
        return $this->readQuery()->borrowings();
    }

    #[Computed]
    public function fines()
    {
        return $this->readQuery()->fines();
    }

    #[On('set-tab')]
    public function setTab(string $tab)
    {
        $this->activeTab = $tab;
    }

    public function setBorrowingFilter(string $filter)
    {
        $this->borrowingFilter = $filter;
        $this->resetPage('borrowingPage');
    }

    #[On('open-status-modal')]
    public function openStatusModal()
    {
        $this->selectedStatusId = $this->user->status_id;
        $this->statusReason = '';
        $this->showStatusModal = true;
    }

    public function closeStatusModal()
    {
        $this->showStatusModal = false;
    }

    public function updateStatus(): void
    {
        $this->validate(['selectedStatusId' => 'required|integer|min:1']);
        app(AccountManagement::class)->setStatus(auth()->user(), (int) $this->id, $this->selectedStatusId);
        $this->showStatusModal = false;
        $this->backendQuery = null;
        unset($this->user);
        $this->dispatch('toast', message: 'Account status updated.', type: 'success');
    }

    public function openEditModal()
    {
        $user = $this->user;
        $person = $this->person;

        $this->editFirstName = $person->first_name ?? '';
        $this->editMiddleName = $person->middle_name ?? '';
        $this->editLastName = $person->last_name ?? '';
        $this->editEmail = $user->email ?? '';
        $this->editContact = $person->contact_num ?? '';

        if ($user->student) {
            $this->editProgram = $user->student->program ?? '';
            $this->editYearLevel = $user->student->year_level ?? '';
            $this->editNote = $user->student->note ?? '';
        }

        $this->showEditModal = true;
    }

    public function closeEditModal()
    {
        $this->showEditModal = false;
    }

    public function saveProfile(): void
    {
        app(AccountManagement::class)->updateProfile(auth()->user(), (int) $this->id, [
            'first_name' => $this->editFirstName, 'middle_name' => $this->editMiddleName,
            'last_name' => $this->editLastName, 'email' => $this->editEmail,
            'contact_num' => $this->editContact,
            'program' => $this->editProgram, 'year_level' => $this->editYearLevel,
            'note' => $this->editNote,
        ]);
        $this->showEditModal = false;
        $this->backendQuery = null;
        unset($this->user);
        $this->dispatch('toast', message: 'Profile updated successfully.', type: 'success');
    }

    #[On('send-password-reset')]
    public function sendPasswordReset(): void
    {
        app(AccountManagement::class)->sendPasswordReset(auth()->user(), (int) $this->id);
        $this->dispatch('toast', message: 'Password reset instructions sent.', type: 'success');
    }

    #[On('toggle-email-verification')]
    public function toggleEmailVerification(): void
    {
        app(AccountManagement::class)->toggleEmailVerification(auth()->user(), (int) $this->id);
        $this->backendQuery = null;
        unset($this->user);
        $this->dispatch('toast', message: 'Email verification updated.', type: 'success');
    }

    public function render()
    {
        $roleName = $this->user?->role?->name;
        $isLibrarian = in_array($roleName, ['Librarian', 'Head Librarian']) || (bool) $this->user?->librarian;

        return view('livewire.pages.dashboard.user-details')
            ->layoutData([
                'title' => 'User Management',
                'subpage' => $isLibrarian ? 'Librarian Profile' : 'Student Profile',
                'activepageRoute' => 'admin.user-management',
            ]);
    }

    private ?AccountOverviewQuery $backendQuery = null;

    private array $backendFilters = [];

    private function readQuery(): AccountOverviewQuery
    {
        $filters = $this->only(['id', 'borrowingFilter']);
        if ($this->backendQuery === null || $filters !== $this->backendFilters) {
            $this->backendFilters = $filters;
            $this->backendQuery = new AccountOverviewQuery(auth()->user(), $filters);
        }

        return $this->backendQuery;
    }
}
