<?php

namespace App\Livewire\Pages\Reservation;

use App\Models\Book;
use App\Models\BookReservation;
use App\Models\Student;
use App\Queries\StaffReservationQuery;
use App\Services\EmployeeRoleService;
use App\Services\ReservationApprovalService;
use App\Services\ReservationService;
use App\Services\ReservationSettings;
use App\Services\ReservationWaitlistService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', [
    'title' => 'Reservations',
    'subpage' => 'Book Reservations',
    'activepageRoute' => 'admin.reservations',
])]
class AdminDashboard extends Component
{
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'all'; // all, pending, approved, fulfilled, cancelled, expired

    #[Url(as: 'time')]
    public string $timeFilter = 'all'; // all, today, this_week, this_month

    public string $sortColumn = 'reservation_date';

    public string $sortDirection = 'desc';

    public int $perPage = 10;

    // View Details Modal
    public bool $showDetailModal = false;

    public bool $showReceipt = false;

    public ?int $selectedReservationId = null;

    // Cancellation Modal
    public bool $showCancelModal = false;

    public ?int $cancelReservationId = null;

    public string $cancelReason = '';

    // Quick Reserve Modal
    public bool $showCreateModal = false;

    public string $createSearchStudent = '';

    public string $createSearchBook = '';

    public ?int $createSelectedStudentId = null;

    public ?int $createSelectedBookId = null;

    public int $createPickupDays = 3;

    public string $createNotes = '';

    // Auto-update expired reservations on load
    public function mount(): void
    {
        $this->checkAndExpireReservations();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTimeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->statusFilter = $tab;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->timeFilter = 'all';
        $this->resetPage();
    }

    #[Computed]
    public function activeFilterCount(): int
    {
        $count = 0;
        if ($this->statusFilter !== 'all') {
            $count++;
        }
        if ($this->timeFilter !== 'all') {
            $count++;
        }

        return $count;
    }

    public function sortBy(string $column): void
    {
        $this->resetPage();
        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'desc';
        }
    }

    /**
     * Mark pending or approved reservations as expired if pickup due date has passed.
     */
    protected function checkAndExpireReservations(): void
    {
        try {
            app(ReservationWaitlistService::class)->expireReservations();
        } catch (\Throwable $e) {
            Log::error('Reservation expiration failed', ['exception' => $e]);
        }
    }

    #[Computed]
    public function stats(): array
    {
        return $this->readQuery()->stats();
    }

    #[Computed]
    public function reservations()
    {
        return $this->readQuery()->reservations();
    }

    #[Computed]
    public function selectedReservation(): ?BookReservation
    {
        return $this->readQuery()->selectedReservation();
    }

    public function viewDetails(int $id): void
    {
        $this->selectedReservationId = $id;
        $this->showDetailModal = true;
    }

    public function closeDetailModal(): void
    {
        $this->showDetailModal = false;
        $this->showReceipt = false;
        $this->selectedReservationId = null;
    }

    /**
     * Approve reservation: marks status as Approved (ID 2), sets approved_date.
     */
    public function approveReservation(int $id): void
    {
        abort_unless(EmployeeRoleService::can('manage_circulation'), 403);

        try {
            app(ReservationApprovalService::class)->approve(auth()->user(), $id);

            $this->dispatch('toast', message: 'Reservation #'.$id.' approved successfully. The copy is reserved for student pickup.', type: 'success');
        } catch (\Throwable $e) {
            if (! $e instanceof \DomainException) {
                report($e);
            }
            $this->dispatch('toast', message: $e instanceof \DomainException ? $e->getMessage() : 'The reservation could not be approved. Please try again.', type: 'error');
        }
    }

    /**
     * Open Cancel Modal
     */
    public function openCancelModal(int $id): void
    {
        $this->cancelReservationId = $id;
        $this->cancelReason = '';
        $this->showCancelModal = true;
    }

    public function closeCancelModal(): void
    {
        $this->showCancelModal = false;
        $this->cancelReservationId = null;
        $this->cancelReason = '';
    }

    /**
     * Cancel Reservation: marks status as Cancelled (ID 4) and releases book copy.
     */
    public function confirmCancelReservation(): void
    {
        abort_unless(EmployeeRoleService::can('manage_circulation'), 403);
        if (! $this->cancelReservationId) {
            return;
        }
        try {
            app(ReservationService::class)->cancel(auth()->user(), $this->cancelReservationId, $this->cancelReason);
            $this->closeCancelModal();
            $this->dispatch('toast', message: 'Reservation cancelled.', type: 'info');
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    /**
     * Fulfill Reservation: student arrives at the desk, book is handed over.
     */
    public function fulfillReservation(int $id): void
    {
        EmployeeRoleService::authorizeBorrow('Unauthorized action. You do not have permission to process item borrowings.');

        $reservation = $this->readQuery()->reservation($id);
        if ((int) $reservation->reservation_status_id !== 2 || ! $reservation->book?->bookDetail?->bookData) {
            $this->dispatch('toast', message: 'This reservation is no longer available for pickup.', type: 'error');

            return;
        }

        $this->redirect(route(EmployeeRoleService::getRoutePrefix().'circulation-desk.borrow', ['reservation' => $id]), navigate: true);
    }

    /**
     * Extend pickup deadline by 3 days
     */
    public function extendPickup(int $id): void
    {
        try {
            $reservation = app(ReservationService::class)->extend(auth()->user(), $id);
            $this->dispatch('toast', message: 'Pickup deadline extended to '.$reservation->due_date->format('M d, Y').'.', type: 'success');
        } catch (\DomainException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        }
    }

    // Modal for creating reservation manually on behalf of a student
    public function openCreateModal(): void
    {
        $this->createSearchStudent = '';
        $this->createSearchBook = '';
        $this->createSelectedStudentId = null;
        $this->createSelectedBookId = null;
        $this->createPickupDays = ReservationSettings::maxPickupDays();
        $this->createNotes = '';
        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
    }

    #[Computed]
    public function searchedStudents()
    {
        return $this->readQuery()->searchedStudents();
    }

    #[Computed]
    public function searchedBooks()
    {
        return $this->readQuery()->searchedBooks();
    }

    public function selectStudent(int $id): void
    {
        $this->createSelectedStudentId = $id;
    }

    public function selectBook(int $id): void
    {
        $this->createSelectedBookId = $id;
    }

    public function submitManualReservation(): void
    {
        abort_unless(EmployeeRoleService::can('manage_circulation'), 403);

        $this->validate([
            'createSelectedStudentId' => 'required|integer|min:1',
            'createSelectedBookId' => 'required|integer|min:1',
            'createPickupDays' => 'required|integer|min:1|max:'.ReservationSettings::maxPickupDays(),
        ], [
            'createSelectedStudentId.required' => 'Please select a student from the list.',
            'createSelectedBookId.required' => 'Please select an available book copy.',
        ]);

        try {
            $detailId = $this->readQuery()->copy($this->createSelectedBookId)?->book_detail_id;
            $reservation = app(ReservationService::class)->create(
                auth()->user(), (int) $this->createSelectedStudentId, (int) $detailId, $this->createSelectedBookId,
                now('Asia/Manila')->addDays($this->createPickupDays)->toDateString(), $this->createNotes, true
            );

            $this->closeCreateModal();
            $this->dispatch('toast', message: 'Manual reservation placed and pre-approved successfully!', type: 'success');
        } catch (ValidationException $exception) {
            $map = ['copyId' => 'createSelectedBookId', 'detailId' => 'createSelectedBookId', 'studentId' => 'createSelectedStudentId', 'date' => 'createPickupDays', 'comment' => 'createNotes'];
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$map[$field] ?? $field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        } catch (\Throwable $e) {
            if (! $e instanceof \DomainException) {
                report($e);
            }
            $this->dispatch('toast', message: $e instanceof \DomainException ? $e->getMessage() : 'The reservation could not be created. Please try again.', type: 'error');
        }
    }

    public function render()
    {
        $routePrefix = auth()->user()?->isAdmin() ? 'admin.' : 'librarian.';

        return view('livewire.pages.reservation.admin-dashboard', [
            'routePrefix' => $routePrefix,
            'reservations' => $this->reservations,
            'stats' => $this->stats,
        ])->layoutData([
            'title' => 'Reservations',
            'subpage' => 'Book Reservations',
            'activepageRoute' => $routePrefix.'reservations',
        ]);
    }

    private function readQuery(): StaffReservationQuery
    {
        return new StaffReservationQuery(auth()->user(), $this->only(['search', 'statusFilter', 'timeFilter', 'sortColumn', 'sortDirection', 'perPage', 'selectedReservationId', 'createSearchStudent', 'createSearchBook']));
    }

    #[Computed]
    public function selectedStudent()
    {
        return $this->readQuery()->student($this->createSelectedStudentId);
    }

    #[Computed]
    public function selectedCopy()
    {
        return $this->readQuery()->copy($this->createSelectedBookId);
    }
}
