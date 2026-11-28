<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\BorrowingTransaction;
use App\Models\Fine;
use App\Models\Student;
use App\Models\Librarian;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Services\AccountManagement;
use Livewire\Attributes\Layout;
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

        if (!$user) {
            abort(404, 'User account not found.');
        }

        if (($user->trashed() || $user->student?->trashed() || $user->librarian?->trashed()) && !\App\Services\EmployeeRoleService::isAdmin()) {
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
        return app(\App\Queries\AccountProfiles::class)->account(auth()->user(), isset($this->id) ? (int) $this->id : null);
    }

    #[Computed]
    public function person()
    {
        if (!$this->user) return null;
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
    public function borrowingStats(): array
    {
        if (!$this->user || !$this->user->student) {
            return [
                'total' => 0,
                'active' => 0,
                'returned' => 0,
                'overdue' => 0,
            ];
        }

        $studentId = $this->user->student->id;
        $now = Carbon::now();

        $total = BorrowingTransaction::where('school_id', $studentId)->count();
        $returned = BorrowingTransaction::where('school_id', $studentId)->whereNotNull('return_date')->count();
        $active = BorrowingTransaction::where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->where('due_date', '>=', $now)
            ->count();
        $overdue = BorrowingTransaction::where('school_id', $studentId)
            ->whereNull('return_date')->whereNull('lost_at')
            ->where('due_date', '<', $now)
            ->count();

        return [
            'total' => $total,
            'active' => $active,
            'returned' => $returned,
            'overdue' => $overdue,
        ];
    }

    #[Computed]
    public function librarianStats(): array
    {
        if (!$this->user || !$this->user->librarian) {
            return ['issued' => 0, 'received' => 0];
        }

        $librarianId = $this->user->librarian->id;
        return [
            'issued' => BorrowingTransaction::where('issued_by_id', $librarianId)->count(),
            'received' => BorrowingTransaction::where('received_by_id', $librarianId)->count(),
        ];
    }

    #[Computed]
    public function finesStats(): array
    {
        if (!$this->user || !$this->user->student) {
            return ['total' => 0, 'pending' => 0, 'paid' => 0];
        }

        $studentId = $this->user->student->id;
        $fines = Fine::where('student_id', $studentId)->get();

        $total = $fines->sum('amount');
        $paid = $fines->where('fine_status', 'paid')->sum('amount');
        $pending = $fines->where('fine_status', 'unpaid')->sum('amount');

        return [
            'total' => $total,
            'pending' => max(0, $pending),
            'paid' => $paid,
            'count' => $fines->count(),
        ];
    }

    #[Computed]
    public function borrowings()
    {
        if (!$this->user || !$this->user->student) {
            return collect();
        }

        $query = BorrowingTransaction::with([
            'book.bookDetail.bookData',
            'issuedBy',
            'receivedBy',
            'issuedCondition',
            'returnCondition',
            'fines',
        ])
        ->where('school_id', $this->user->student->id)
        ->latest('issued_date');

        $now = Carbon::now();

        if ($this->borrowingFilter === 'active') {
            $query->whereNull('return_date')->whereNull('lost_at')->where('due_date', '>=', $now);
        } elseif ($this->borrowingFilter === 'overdue') {
            $query->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', $now);
        } elseif ($this->borrowingFilter === 'returned') {
            $query->whereNotNull('return_date');
        }

        return $query->paginate(8, ['*'], 'borrowingPage');
    }

    #[Computed]
    public function fines()
    {
        if (!$this->user || !$this->user->student) {
            return collect();
        }

        return Fine::with(['fineType', 'transaction.book.bookDetail.bookData'])
            ->where('student_id', $this->user->student->id)
            ->latest()
            ->paginate(8, ['*'], 'finesPage');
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
        $this->validate(['selectedStatusId' => 'required|integer|exists:account_statuses,id']);
        app(AccountManagement::class)->setStatus(auth()->user(), (int) $this->id, $this->selectedStatusId);
        $this->showStatusModal = false;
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
}
