<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Account;
use App\Models\AccountStatus;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Services\AccountManagement;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'User Management', 'subpage' => 'Student Details', 'activepageRoute' => 'admin.user-management'])]
class StudentDetail extends Component
{
    use \Livewire\WithPagination;
    #[Locked]
    public int|string|null $userId = null;
    public string $activeTab = 'overview'; // 'overview', 'personal', 'account', 'history', 'reservations'
    #[Locked]
    public bool $isProfile = false;

    // Status management modal
    public bool $showStatusModal = false;
    public ?int $selectedStatusId = null;

    // Delete & Disable student modals
    public bool $showDeleteModal = false;
    public bool $showDisableModal = false;
    public ?int $paymentFineId = null;

    // Edit profile modal
    public bool $showEditModal = false;
    public string $editFirstName = '';
    public string $editMiddleName = '';
    public string $editLastName = '';
    public string $editEmail = '';
    public string $editContact = '';
    public string $editProgram = '';
    public string $editYearLevel = '';
    public string $editGender = '';
    public string $editNote = '';

    // Reserve Book Modal
    public bool $showReserveModal = false;
    public string $reserveSearchBook = '';
    public ?int $selectedBookId = null;
    public int $reservePickupDays = 3;
    public string $reserveComment = '';

    public function mount($userId = null, $id = null, $isProfile = false): void
    {
        $this->isProfile = $isProfile;
        if ($isProfile && request()->query('tab') === 'reservations') {
            $this->activeTab = 'reservations';
        }
        $this->userId = $userId ?? $id ?? request()->route('id') ?? request()->route('userId') ?? request()->route('user');
        if (! $this->userId && auth()->check()) {
            $this->userId = auth()->id();
        }
        $user = $this->user;

        if ($user) {
            if (($user->trashed() || $user->student?->trashed()) && !\App\Services\EmployeeRoleService::isAdmin()) {
                abort(404, 'Student account not found.');
            }

            $authUser = auth()->user();
            if ($authUser && $authUser->id !== $user->id && !\App\Services\EmployeeRoleService::canViewStudents($authUser)) {
                abort(403, 'Unauthorized action. You do not have permission to view student information.');
            }

            $this->selectedStatusId = $user->status_id;
            $student = $user->student;
            $this->editFirstName = $student->first_name ?? '';
            $this->editMiddleName = $student->middle_name ?? '';
            $this->editLastName = $student->last_name ?? '';
            $this->editEmail = $user->email ?? '';
            $this->editContact = $student->contact_num ?? '';
            $this->editProgram = $student->program ?? '';
            $this->editYearLevel = $student->year_level ?? '';
            $this->editGender = $student->gender ?? '';
            $this->editNote = $student->note ?? '';
        }
    }

    #[Computed]
    public function user()
    {
        return app(\App\Queries\AccountProfiles::class)->student(auth()->user(), isset($this->userId) ? (int) $this->userId : null);
    }

    #[Computed]
    public function student()
    {
        return $this->user?->student;
    }

    #[Computed]
    public function fullName(): string
    {
        $student = $this->student;
        if ($student) {
            $parts = array_filter([$student->first_name, $student->middle_name, $student->last_name]);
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
    public function formattedDob(): string
    {
        $dob = $this->student?->date_of_birth;
        if (empty($dob)) {
            return 'Not specified';
        }

        try {
            return \Carbon\Carbon::parse($dob)->format('M d, Y');
        } catch (\Throwable $e) {
            try {
                return \Carbon\Carbon::createFromFormat('m-Y', $dob)->format('M Y');
            } catch (\Throwable $e2) {
                try {
                    return \Carbon\Carbon::createFromFormat('m/Y', $dob)->format('M Y');
                } catch (\Throwable $e3) {
                    return (string) $dob;
                }
            }
        }
    }

    private function loanQuery()
    {
        return app(\App\Queries\AccountProfiles::class)->loans($this->student?->id ?? 0);
    }

    #[Computed]
    public function activeLoans()
    {
        return $this->loanQuery()->whereNull('return_date')->whereNull('lost_at')
            ->orderByDesc('issued_date')->orderByDesc('id')->paginate(10, ['*'], 'profile_active');
    }

    #[Computed]
    public function activeLoansCount(): int
    {
        return $this->loanQuery()->whereNull('return_date')->whereNull('lost_at')->count();
    }

    #[Computed]
    public function overdueLoansCount(): int
    {
        return $this->loanQuery()->whereNull('return_date')->whereNull('lost_at')->where('due_date', '<', now())->count();
    }

    #[Computed]
    public function unpaidFinesTotal(): float
    {
        return (float) app(\App\Queries\AccountProfiles::class)->fines($this->student?->id ?? 0)->where('fine_status', 'unpaid')->sum('amount');
    }

    #[Computed]
    public function fines()
    {
        return app(\App\Queries\AccountProfiles::class)->fines($this->student?->id ?? 0)
            ->orderByDesc('id')->paginate(10, ['*'], 'profile_fines');
    }

    #[Computed]
    public function paymentFine()
    {
        return app(\App\Queries\AccountProfiles::class)->fines($this->student?->id ?? 0)->find($this->paymentFineId);
    }

    public function openFinePayment(int $fineId): void
    {
        abort_unless(\App\Services\EmployeeRoleService::canManageFines(auth()->user()), 403);
        $fine = app(\App\Queries\AccountProfiles::class)->fines($this->student?->id ?? 0)->find($fineId);
        abort_unless($fine && $fine->fine_status === 'unpaid', 404);
        if ($fine->fineType?->name === 'Overdue') {
            $prefix = \App\Services\EmployeeRoleService::getRoutePrefix();
            $this->redirect(route($prefix . 'circulation-desk.fine-payments', ['student' => $this->student->id, 'fine' => $fineId]), navigate: true);
            return;
        }
        $this->paymentFineId = $fineId;
    }

    public function confirmFinePayment(): void
    {
        abort_unless(\App\Services\EmployeeRoleService::canManageFines(auth()->user()), 403);
        $librarian = auth()->user()?->librarian;
        if (! $librarian) {
            $this->dispatch('toast', message: 'A librarian profile is required to record this payment.', type: 'error');
            return;
        }

        abort_unless($this->student && $this->paymentFineId, 404);
        abort_if($this->paymentFine?->fineType?->name === 'Overdue', 403);
        try {
            app(\App\Services\FineService::class)->confirmPayment($this->paymentFineId, $this->student->id, $librarian);
            $this->paymentFineId = null;
            unset($this->user, $this->student, $this->unpaidFinesTotal, $this->fines, $this->paymentFine);
            $this->dispatch('toast', message: 'Payment confirmed. The fine is now paid.', type: 'success');
        } catch (\DomainException $e) {
            $this->paymentFineId = null;
            unset($this->user, $this->student, $this->unpaidFinesTotal, $this->fines, $this->paymentFine);
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    #[Computed]
    public function recentActivity()
    {
        return $this->loanQuery()->orderByRaw('COALESCE(return_date, issued_date, created_at) DESC')->orderByDesc('id')->limit(6)->get();
    }

    #[Computed]
    public function circulationHistory()
    {
        return $this->loanQuery()->orderByDesc('issued_date')->orderByDesc('id')->paginate(10, ['*'], 'profile_history');
    }

    #[Computed]
    public function statuses()
    {
        return AccountStatus::orderBy('id')->get();
    }

    #[Computed]
    public function activeReservations()
    {
        return app(\App\Queries\AccountProfiles::class)->reservations($this->student?->id ?? 0)
            ->whereIn('reservation_status_id', [1, 2])->orderByDesc('id')->paginate(10, ['*'], 'profile_holds');
    }

    #[Computed]
    public function activeReservationsCount(): int
    {
        return app(\App\Queries\AccountProfiles::class)->reservations($this->student?->id ?? 0)
            ->whereIn('reservation_status_id', [1, 2])->count();
    }

    #[Computed]
    public function pastReservations()
    {
        return app(\App\Queries\AccountProfiles::class)->reservations($this->student?->id ?? 0)
            ->whereNotIn('reservation_status_id', [1, 2])->orderByDesc('id')->paginate(10, ['*'], 'profile_past_holds');
    }

    #[Computed]
    public function searchedAvailableBooks()
    {
        $term = trim($this->reserveSearchBook);
        if (strlen($term) < 2) {
            return collect();
        }

        return \App\Models\Book::with(['bookDetail.bookData.authors'])
            ->whereNull('deleted_at')
            ->where('status', 'available')
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(status)'), ['disabled', 'archived'])
            ->whereHas('bookDetail', fn($bd) => $bd->whereNull('deleted_at')->whereDoesntHave('periodicalIssue', fn ($issue) => $issue->where('borrowable', false))->whereHas('bookData', fn($b) => $b->whereNull('deleted_at')))
            ->where(function ($q) use ($term) {
                $q->where('accession_number', 'like', "%{$term}%")
                  ->orWhereHas('bookDetail.bookData', function ($b) use ($term) {
                      $b->where('book_title', 'like', "%{$term}%");
                  });
            })
            ->limit(6)
            ->get();
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['overview', 'personal', 'account', 'history', 'reservations'])) {
            $this->activeTab = $tab;
        }
    }

    public function openReserveModal(): void
    {
        $this->reserveSearchBook = '';
        $this->selectedBookId = null;
        $this->reservePickupDays = \App\Services\ReservationSettings::maxPickupDays();
        $this->reserveComment = '';
        $this->showReserveModal = true;
    }

    public function closeReserveModal(): void
    {
        $this->showReserveModal = false;
        $this->selectedBookId = null;
    }

    public function selectReserveBook(int $bookId): void
    {
        $this->selectedBookId = $bookId;
    }

    public function confirmProfileReservation(): void
    {
        if ($this->user?->reservations_blocked) {
            $this->dispatch('toast', message: 'This account cannot place reservations.', type: 'error');
            return;
        }
        $this->validate([
            'selectedBookId' => 'required|exists:books,id',
            'reservePickupDays' => 'required|integer|min:1|max:' . \App\Services\ReservationSettings::maxPickupDays(),
        ], [
            'selectedBookId.required' => 'Please select an available book copy.',
        ]);

        $student = $this->student;
        if (!$student) {
            $this->dispatch('toast', message: 'No student profile found.', type: 'error');
            return;
        }

        try {
            $detailId = \App\Models\Book::whereKey($this->selectedBookId)->value('book_detail_id');
            $reservation = app(\App\Services\ReservationService::class)->create(
                auth()->user(), (int) $student->id, (int) $detailId, $this->selectedBookId,
                now('Asia/Manila')->addDays($this->reservePickupDays)->toDateString(), $this->reserveComment
            );

            $this->closeReserveModal();
            $this->activeTab = 'reservations';
            unset($this->activeReservations, $this->pastReservations, $this->activeReservationsCount);
            unset($this->user);
            $this->dispatch('toast', message: 'Book reservation placed successfully! Please claim it before the deadline.', type: 'success');
        } catch (\Throwable $e) {
            $this->dispatch('toast', message: $e instanceof \DomainException ? $e->getMessage() : 'The reservation could not be completed. Please try again.', type: 'error');
        }
    }

    public function setReservationBlock(bool $blocked): void
    {
        app(AccountManagement::class)->setReservationBlock(auth()->user(), (int) $this->userId, $blocked);
        unset($this->user);
        $this->dispatch('toast', message: $blocked ? 'Reservations blocked for this account.' : 'Reservation access restored.', type: 'success');
    }

    public function cancelReservation(int $id): void
    {
        try {
            app(\App\Services\ReservationService::class)->cancel(auth()->user(), $id);
            unset($this->activeReservations, $this->pastReservations, $this->activeReservationsCount, $this->user);
            $this->dispatch('toast', message: 'Reservation cancelled.', type: 'info');
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    public function openEditModal(): void
    {
        $student = $this->student;
        if ($student) {
            $this->editFirstName = $student->first_name ?? '';
            $this->editMiddleName = $student->middle_name ?? '';
            $this->editLastName = $student->last_name ?? '';
            $this->editEmail = $this->user->email ?? '';
            $this->editContact = $student->contact_num ?? '';
            $this->editProgram = $student->program ?? '';
            $this->editYearLevel = $student->year_level ?? '';
            $this->editGender = $student->gender ?? '';
            $this->editNote = $student->note ?? '';
        }
        $this->showEditModal = true;
    }

    public function closeEditModal(): void
    {
        $this->showEditModal = false;
    }

    public function saveEditModal(): void
    {
        app(AccountManagement::class)->updateProfile(auth()->user(), (int) $this->userId, [
            'first_name' => $this->editFirstName, 'middle_name' => $this->editMiddleName,
            'last_name' => $this->editLastName, 'email' => $this->editEmail,
            'contact_num' => $this->editContact,
            'gender' => $this->editGender, 'program' => $this->editProgram,
            'year_level' => $this->editYearLevel, 'note' => $this->editNote,
        ]);
        $this->showEditModal = false;
        unset($this->user);
        $this->dispatch('toast', message: 'Profile updated successfully.', type: 'success');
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

    #[On('open-disable-modal')]
    public function openDisableModal(): void
    {
        $this->showDisableModal = true;
    }

    public function closeDisableModal(): void
    {
        $this->showDisableModal = false;
    }

    #[On('disable-student-account')]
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

    #[On('enable-student-account')]
    #[On('undo-disable-student')]
    public function enableAccount(): void
    {
        app(AccountManagement::class)->restore(auth()->user(), (int) $this->userId);
        unset($this->user);
        $this->dispatch('toast', message: 'Account restored.', type: 'success');
    }

    #[On('open-delete-modal')]
    public function openDeleteModal(): void
    {
        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
    }

    public function deleteStudent(): void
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
        return view('livewire.pages.dashboard.student-detail', [
            'user' => $this->user,
            'student' => $this->student,
            'fullName' => $this->fullName,
            'initials' => $this->initials,
            'formattedDob' => $this->formattedDob,
            'activeLoans' => $this->activeLoans,
            'activeLoansCount' => $this->activeLoansCount,
            'overdueLoansCount' => $this->overdueLoansCount,
            'unpaidFinesTotal' => $this->unpaidFinesTotal,
            'recentActivity' => $this->recentActivity,
            'circulationHistory' => $this->circulationHistory,
            'statuses' => $this->statuses,
        ]);
    }
}
