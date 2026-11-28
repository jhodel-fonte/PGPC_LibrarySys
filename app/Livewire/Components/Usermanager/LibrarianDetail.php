<?php

namespace App\Livewire\Components\Usermanager;

use App\Models\Account;
use App\Models\AccountStatus;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Services\AccountManagement;
use Livewire\Attributes\On;
use Livewire\Component;

class LibrarianDetail extends Component
{
    #[Locked]
    public int|string|null $userId = null;
    public string $activeTab = 'personal'; // 'personal', 'account'
    #[Locked]
    public bool $isProfile = false;

    // Status management modal
    public bool $showStatusModal = false;
    public ?int $selectedStatusId = null;

    // Delete & Disable modals
    public bool $showDeleteModal = false;
    public bool $showDisableModal = false;

    // Edit profile modal
    public bool $showEditModal = false;
    public string $editFirstName = '';
    public string $editMiddleName = '';
    public string $editLastName = '';
    public string $editEmail = '';
    public string $editContact = '';
    public string $editSchoolId = '';

    public function mount($userId = null, $isProfile = false): void
    {
        $this->isProfile = $isProfile;
        $this->userId = $userId ?? request()->route('id') ?? request()->route('userId') ?? request()->route('user');
        if (! $this->userId && auth()->check()) {
            $this->userId = auth()->id();
        }
        $user = $this->user;

        if ($user) {
            if (($user->trashed() || $user->librarian?->trashed()) && !\App\Services\EmployeeRoleService::isAdmin()) {
                abort(404);
            }
            $this->selectedStatusId = $user->status_id;
            $librarian = $user->librarian;
            $this->editFirstName = $librarian->first_name ?? '';
            $this->editMiddleName = $librarian->middle_name ?? '';
            $this->editLastName = $librarian->last_name ?? '';
            $this->editEmail = $user->email ?? '';
            $this->editContact = $librarian->contact_num ?? '';
            $this->editSchoolId = $librarian->school_id_number ?? '';
        }
    }

    #[Computed]
    public function user()
    {
        return app(\App\Queries\AccountProfiles::class)->librarian(auth()->user(), isset($this->userId) ? (int) $this->userId : null);
    }

    #[Computed]
    public function librarian()
    {
        return $this->user?->librarian;
    }

    #[Computed]
    public function fullName(): string
    {
        $librarian = $this->librarian;
        if ($librarian) {
            $parts = array_filter([$librarian->first_name, $librarian->middle_name, $librarian->last_name]);
            return implode(' ', $parts);
        }
        return $this->user->username ?? 'N/A';
    }

    #[Computed]
    public function initials(): string
    {
        $name = $this->fullName;
        return collect(explode(' ', $name))
            ->map(fn($n) => substr($n, 0, 1))
            ->take(2)
            ->join('');
    }

    #[Computed]
    public function statuses()
    {
        return AccountStatus::orderBy('id')->get();
    }

    #[Computed]
    public function assignedPermissions(): array
    {
        $user = $this->user;
        $isHead = $user?->role?->name === 'Head Librarian';
        $defaultPerms = config('settings.librarian_role_permission.' . ($isHead ? 'librarian_head' : 'librarian'), []);

        $catalog = [
            // Administration
            'manage_users' => [
                'title' => 'User Management',
                'description' => 'Full access to student profile operations.',
                'group' => 'Administration',
            ],
            'view_students' => [
                'title' => 'View Student Records',
                'description' => 'Search, filter, and view student profiles and library cards.',
                'group' => 'Administration',
            ],
            'create_students' => [
                'title' => 'Register Students',
                'description' => 'Register new student accounts into the system.',
                'group' => 'Administration',
            ],
            'edit_students' => [
                'title' => 'Edit Student Info',
                'description' => 'Update student identity, contact numbers, and year levels.',
                'group' => 'Administration',
            ],
            'delete_students' => [
                'title' => 'Delete Students',
                'description' => 'Soft-delete student accounts and revoke access.',
                'group' => 'Administration',
            ],
            'manage_librarian' => [
                'title' => 'Staff Management',
                'description' => 'Manage library staff accounts and role privileges.',
                'group' => 'Administration',
            ],

            // Cataloging
            'manage_catalog' => [
                'title' => 'Catalog Management',
                'description' => 'Full access to bibliographic records, copies, and classifications.',
                'group' => 'Cataloging',
            ],
            'view_catalog' => [
                'title' => 'Catalog Access (View Only)',
                'description' => 'Search and browse through collection items and metadata.',
                'group' => 'Cataloging',
            ],
            'create_book' => [
                'title' => 'Add Books & Copies',
                'description' => 'Register new titles and physical accession copies.',
                'group' => 'Cataloging',
            ],
            'edit_book' => [
                'title' => 'Edit Book Metadata',
                'description' => 'Edit classifications, publishers, editions, and copy status.',
                'group' => 'Cataloging',
            ],
            'delete_book' => [
                'title' => 'Delete Book Copies',
                'description' => 'Archive or delete physical copies and book records.',
                'group' => 'Cataloging',
            ],

            // Circulation
            'manage_circulation' => [
                'title' => 'Circulation Operations',
                'description' => 'Full access to issue books, process returns, and reservations.',
                'group' => 'Circulation',
            ],
            'view_circulation' => [
                'title' => 'View Circulation Logs',
                'description' => 'Inspect active loans, overdue lists, and return logs.',
                'group' => 'Circulation',
            ],
            'borrow_book' => [
                'title' => 'Issue Loans (Borrow)',
                'description' => 'Check out physical books to authenticated students.',
                'group' => 'Circulation',
            ],
            'return_book' => [
                'title' => 'Process Returns (Check-In)',
                'description' => 'Receive returned copies and record physical conditions.',
                'group' => 'Circulation',
            ],
            'manage_fines' => [
                'title' => 'Fines & Payments',
                'description' => 'Assess overdue penalties and collect fine payments.',
                'group' => 'Circulation',
            ],

            // System & Reports
            'manage_system' => [
                'title' => 'System Settings',
                'description' => 'Access system configuration, policies, and backups.',
                'group' => 'System & Reports',
            ],
            'view_reports' => [
                'title' => 'Analytics & Reports',
                'description' => 'Generate and export circulation, inventory, and activity reports.',
                'group' => 'System & Reports',
            ],
        ];

        $result = [];
        foreach ($catalog as $key => $info) {
            $allowed = in_array($key, $defaultPerms, true);
            // Check direct account overrides if present
            $override = $user?->permissions->firstWhere('name', $key);
            if ($override) {
                $allowed = (bool) $override->pivot->is_allowed;
            }

            $result[$key] = array_merge($info, ['allowed' => $allowed]);
        }

        return $result;
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
    }

    public function openEditModal(): void
    {
        $librarian = $this->librarian;
        if ($librarian) {
            $this->editFirstName = $librarian->first_name ?? '';
            $this->editMiddleName = $librarian->middle_name ?? '';
            $this->editLastName = $librarian->last_name ?? '';
            $this->editEmail = $this->user->email ?? '';
            $this->editContact = $librarian->contact_num ?? '';
            $this->editSchoolId = $librarian->school_id_number ?? '';
        }
        $this->showEditModal = true;
    }

    public function closeEditModal(): void
    {
        $this->showEditModal = false;
    }

    public function openStatusModal(): void
    {
        $this->selectedStatusId = $this->user?->status_id;
        $this->showStatusModal = true;
    }

    public function closeStatusModal(): void
    {
        $this->showStatusModal = false;
    }

    public function updateStatus(): void
    {
        $this->validate(['selectedStatusId' => 'required|integer|exists:account_statuses,id']);
        app(AccountManagement::class)->setStatus(auth()->user(), (int) $this->userId, $this->selectedStatusId);
        $this->showStatusModal = false;
        unset($this->user);
        $this->dispatch('toast', message: 'Account status updated.', type: 'success');
    }

    public function toggleEmailVerification(): void
    {
        app(AccountManagement::class)->toggleEmailVerification(auth()->user(), (int) $this->userId);
        unset($this->user);
        $this->dispatch('toast', message: 'Email verification updated.', type: 'success');
    }

    public function sendPasswordReset(): void
    {
        app(AccountManagement::class)->sendPasswordReset(auth()->user(), (int) $this->userId);
        $this->dispatch('toast', message: 'Password reset instructions sent.', type: 'success');
    }

    public function openDisableModal(): void
    {
        $this->showDisableModal = true;
    }

    public function closeDisableModal(): void
    {
        $this->showDisableModal = false;
    }

    public function disableAccount(): void
    {
        try {
            app(AccountManagement::class)->delete(auth()->user(), (int) $this->userId);
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
            return;
        }
        $this->showDisableModal = false;
        $this->showDeleteModal = false;
        unset($this->user);
        $this->dispatch('toast', message: 'Account disabled.', type: 'success');
        $this->redirect(route(\App\Services\EmployeeRoleService::getRoutePrefix().'user-management'), navigate: true);
        $this->skipRender();
    }

    #[On('undo-disable-librarian')]
    public function undoDisableLibrarian(): void
    {
        $this->enableAccount();
    }

    public function enableAccount(): void
    {
        app(AccountManagement::class)->restore(auth()->user(), (int) $this->userId);
        unset($this->user);
        $this->dispatch('toast', message: 'Account restored.', type: 'success');
    }

    public function openDeleteModal(): void
    {
        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
    }

    public function deleteLibrarian(): void
    {
        try {
            app(AccountManagement::class)->delete(auth()->user(), (int) $this->userId);
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
            return;
        }
        $this->showDisableModal = false;
        $this->showDeleteModal = false;
        unset($this->user);
        $this->dispatch('toast', message: 'Account disabled.', type: 'success');
        $this->redirect(route(\App\Services\EmployeeRoleService::getRoutePrefix().'user-management'), navigate: true);
        $this->skipRender();
    }

    public function render()
    {
        return view('livewire.components.usermanager.librarian-detail');
    }
}
