<?php

namespace App\Livewire\Pages\Main;

use App\Queries\PublicCatalogDetailQuery;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class Book extends Component
{
    public int|string|null $identifier = null;

    public ?int $bookDetailId = null;

    public ?array $book = null;

    public string $activeTab = 'overview';

    public bool $isBookmarked = false;

    public bool $reservationModalOpen = false;

    public ?string $reserveStatus = null;

    public ?string $reserveMessage = null;

    public bool $readyToLoad = false;

    public function mount($identifier = null)
    {
        $this->identifier = $identifier ?? request('identifier') ?? request('id');
        $this->loadBookData();
        $this->readyToLoad = true;
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
    }

    public function toggleBookmark(): void
    {
        $list = session()->get('my_book_list', []);
        $bookId = $this->book['accession_no'] ?? $this->book['id'] ?? null;

        if ($bookId) {
            if (in_array($bookId, $list)) {
                $list = array_diff($list, [$bookId]);
                $this->isBookmarked = false;
            } else {
                $list[] = $bookId;
                $this->isBookmarked = true;
            }
            session()->put('my_book_list', array_values($list));
        }
    }

    public function openReserveModal()
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }
        $user = Auth::user();
        if ($user && method_exists($user, 'isStudent') && $user->isStudent() && ! $user->isApprovedStudent()) {
            return redirect()->to($user->getVerificationRedirectRoute());
        }
        $this->reserveStatus = null;
        $this->reservationModalOpen = true;
    }

    public function closeReserveModal(): void
    {
        $this->reservationModalOpen = false;
        $this->reserveStatus = null;
    }

    public function confirmReservation()
    {
        return redirect()->route('student.reservations');
    }

    public function loadBookData(): void
    {
        $data = app(PublicCatalogDetailQuery::class)->detail($this->identifier, request()->routeIs('opac.book.catalog'));
        $this->book = $data['book'];
        $this->bookDetailId = $data['bookDetailId'];
        $bookId = $this->book['accession_no'] ?? $this->book['id'] ?? null;
        $this->isBookmarked = $bookId && in_array($bookId, session()->get('my_book_list', []));
    }

    public function getSimilarBooks(): array
    {
        return app(PublicCatalogDetailQuery::class)->similar($this->bookDetailId);
    }

    public function render()
    {
        $otherWorks = app(PublicCatalogDetailQuery::class)->authorWorks($this->bookDetailId, $this->activeTab);

        return view('livewire.pages.main.book', compact('otherWorks'))->layout('components.layouts.home', ['title' => $this->book['title'] ?? 'Book Details']);
    }
}
