<?php

namespace App\Livewire\Pages\Reservation;

use App\Models\BookDetail;
use App\Models\Student;
use App\Models\UserHistory;
use App\Queries\StudentReservationQuery;
use App\Services\RecommendationService;
use App\Services\ReservationService;
use App\Services\ReservationSettings;
use App\Services\ReservationWaitlistService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', [
    'title' => 'Reserve a Book',
    'subpage' => 'Browse & Reserve',
    'activepageRoute' => 'student.reservations',
])]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'category')]
    public string $selectedCategory = 'all';

    public int $perPage = 8;

    public bool $browseAll = false;

    public function showRecommendations(): void
    {
        $this->reset(['search', 'selectedCategory', 'browseAll']);
        $this->resetPage();
    }

    public function refreshRecommendations(): void
    {
        $account = Auth::user();
        if (! $account) {
            return;
        }

        try {
            $lastViewedIsbn = $this->readQuery()->lastViewedIsbn();
            app(RecommendationService::class)->refreshFor(
                $account, $lastViewedIsbn, $lastViewedIsbn ? UserHistory::RATING_VIEW : null
            );
            $account->unsetRelation('recommendation');
            unset($this->recommendedBooks);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    #[Computed]
    public function recommendedBooks()
    {
        return $this->readQuery()->recommendedBooks();
    }

    // Reservation Modal state
    public bool $showModal = false;

    public ?int $selectedBookDetailId = null;

    public ?int $selectedBookCopyId = null;

    public string $pickupDate = '';

    public string $studentComment = '';

    public bool $isSubmitting = false;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedCategory(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function currentStudent(): ?Student
    {
        return $this->readQuery()->currentStudent();
    }

    #[Computed]
    public function categories()
    {
        return $this->readQuery()->categories();
    }

    #[Computed]
    public function activeReservationsCount(): int
    {
        return $this->readQuery()->activeReservationsCount();
    }

    #[Computed]
    public function catalogBooks()
    {
        return $this->readQuery()->catalogBooks();
    }

    #[Computed]
    public function selectedBookDetail(): ?BookDetail
    {
        return $this->readQuery()->selectedBookDetail();
    }

    public function openReservationModal(int $bookDetailId): void
    {
        $detail = (new StudentReservationQuery(auth()->user(), ['selectedBookDetailId' => $bookDetailId]))->selectedBookDetail();

        if (! $detail) {
            $this->dispatch('toast', message: 'This item is for counter loan only and cannot be reserved online.', type: 'error');

            return;
        }

        $this->selectedBookDetailId = $detail->id;
        $firstAvailableCopy = $detail?->books->first();

        $this->selectedBookCopyId = $firstAvailableCopy?->id;
        $this->pickupDate = now('Asia/Manila')->addDay()->toDateString();
        $this->studentComment = '';
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->selectedBookDetailId = null;
        $this->selectedBookCopyId = null;
        $this->studentComment = '';
    }

    public function submitReservation()
    {
        if (Auth::user()?->reservations_blocked) {
            $this->dispatch('toast', message: 'Your account cannot place reservations. Please contact the library.', type: 'error');

            return;
        }

        $detail = $this->selectedBookDetail;

        if (! $detail) {
            $this->dispatch('toast', message: 'This item is for counter loan only and cannot be reserved online.', type: 'error');

            return;
        }

        if (! $this->selectedBookCopyId) {
            try {
                app(ReservationWaitlistService::class)->join($detail->id, Auth::user());
                $this->closeModal();
                $this->dispatch('toast', message: 'You joined the waitlist. We will notify you when a copy is reserved for you.', type: 'success');
            } catch (\Throwable $e) {
                if (! $e instanceof \DomainException) {
                    report($e);
                }
                $this->dispatch('toast', message: $e instanceof \DomainException ? $e->getMessage() : 'The waitlist request could not be completed. Please try again.', type: 'error');
            }

            return;
        }

        $this->validate([
            'selectedBookCopyId' => 'required|integer|min:1',
            'pickupDate' => 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Manila')->addDay()->toDateString().'|before_or_equal:'.now('Asia/Manila')->addDays(ReservationSettings::maxPickupDays())->toDateString(),
        ], [
            'selectedBookCopyId.required' => 'An available book copy could not be determined.',
        ]);

        $student = $this->currentStudent;
        if (! $student) {
            $this->dispatch('toast', message: 'No student profile detected. Please log in as a student.', type: 'error');

            return;
        }

        $this->isSubmitting = true;

        try {
            $reservation = app(ReservationService::class)->create(
                Auth::user(), (int) $student->id, (int) $this->selectedBookDetailId,
                $this->selectedBookCopyId, $this->pickupDate, $this->studentComment
            );

            $this->closeModal();
            $this->isSubmitting = false;

            return redirect()->route('student.reservations.confirmation', ['reservation' => str_pad((string) $reservation->id, 5, '0', STR_PAD_LEFT)]);
        } catch (ValidationException $exception) {
            $this->isSubmitting = false;
            $map = ['copyId' => 'selectedBookCopyId', 'detailId' => 'selectedBookCopyId', 'studentId' => 'selectedBookCopyId', 'date' => 'pickupDate', 'comment' => 'studentComment'];
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$map[$field] ?? $field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        } catch (\Throwable $e) {
            $this->isSubmitting = false;
            $this->dispatch('toast', message: $e instanceof \DomainException ? $e->getMessage() : 'The reservation could not be completed. Please try again.', type: 'error');
        }
    }

    public function render()
    {
        return view('livewire.pages.reservation.index', $this->readQuery()->data());
    }

    public function leaveWaitlist(int $id): void
    {
        app(ReservationWaitlistService::class)->leave(auth()->user(), $id);
        $this->dispatch('toast', message: 'You left the waitlist.', type: 'success');
    }

    private function readQuery(): StudentReservationQuery
    {
        return new StudentReservationQuery(auth()->user(), $this->only(['search', 'selectedCategory', 'perPage', 'selectedBookDetailId']));
    }
}
