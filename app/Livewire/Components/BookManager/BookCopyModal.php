<?php

namespace App\Livewire\Components\BookManager;

use App\Models\Book;
use App\Models\BookDetail;
use App\Queries\CatalogLookupQuery;
use App\Services\CatalogCopyService;
use Livewire\Attributes\On;
use Livewire\Component;

class BookCopyModal extends Component
{
    public bool $isOpen = false;

    public bool $isMultiple = false;

    public bool $isEditing = false;

    public ?int $copyId = null;

    public int $addedCount = 0;

    public ?int $bookDetailId = null;

    public ?BookDetail $bookDetail = null;

    public string $accessionNumber = '';

    public string $uniqueCode = '';

    public string $location = '';

    public ?int $conditionId = null;

    public string $status = 'available';

    public string $notes = '';

    protected function rules(): array
    {
        return ['accessionNumber' => 'required|string|max:255', 'uniqueCode' => 'nullable|string|max:255', 'location' => 'required|string|max:255', 'conditionId' => 'required|integer|min:1', 'status' => 'required|string|in:available,borrowed,reserved,damaged,lost,maintenance', 'notes' => 'nullable|string|max:500'];
    }

    protected function messages(): array
    {
        return [
            'accessionNumber.required' => 'Accession number is required.',
            'accessionNumber.unique' => 'This accession number is already assigned to another copy.',
            'location.required' => 'Shelf location is required.',
            'conditionId.required' => 'Physical condition is required.',
            'status.required' => 'Status is required.',
            'uniqueCode.unique' => 'This unique code is already assigned to another book copy.',
        ];
    }

    #[On('open-add-copy')]
    #[On('open-book-copy-modal')]
    public function openAddCopy($bookDetailId = null, $isMultiple = false): void
    {
        $this->isEditing = false;
        $this->copyId = null;

        $id = is_array($bookDetailId) ? ($bookDetailId['bookDetailId'] ?? $bookDetailId['id'] ?? null) : $bookDetailId;
        if (is_array($bookDetailId) && isset($bookDetailId['isMultiple'])) {
            $this->isMultiple = (bool) $bookDetailId['isMultiple'];
        } else {
            $this->isMultiple = (bool) $isMultiple;
        }

        if (! $id) {
            return;
        }

        $this->bookDetailId = (int) $id;
        $this->bookDetail = app(CatalogLookupQuery::class)->detail(auth()->user(), $this->bookDetailId);

        if (! $this->bookDetail) {
            return;
        }

        $this->resetErrorBag();
        $this->accessionNumber = '';
        $this->notes = '';
        $this->status = 'available';
        $this->addedCount = 0;

        // Auto-generate unique barcode
        $this->generateUniqueCode();

        // Pre-fill location from existing copies or call number
        $existingLocation = $this->bookDetail->books->pluck('location')->filter()->first();
        $this->location = $existingLocation ?: ($this->bookDetail->call_number ?: '231');

        // Pre-fill default condition (Good or first)
        $defaultCondition = app(CatalogLookupQuery::class)->defaultCondition(auth()->user());
        $this->conditionId = $defaultCondition ? $defaultCondition->id : null;

        $this->isOpen = true;
        $this->dispatch('focus-accession-input');
    }

    #[On('open-edit-copy')]
    public function openEditCopy($copyId = null): void
    {
        $id = is_array($copyId) ? ($copyId['copyId'] ?? $copyId['id'] ?? null) : $copyId;
        if (! $id) {
            return;
        }

        $copy = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $id);

        if (! $copy) {
            return;
        }

        $this->resetErrorBag();
        $this->isEditing = true;
        $this->isMultiple = false;
        $this->copyId = $copy->id;
        $this->bookDetailId = $copy->book_detail_id;
        $this->bookDetail = $copy->bookDetail;

        $this->accessionNumber = (string) $copy->accession_number;
        $this->uniqueCode = (string) ($copy->code ?? '');
        $this->location = (string) ($copy->location ?? '');
        $this->conditionId = $copy->book_condition_id;
        $this->status = (string) ($copy->status ?? 'available');
        $this->notes = '';

        $this->isOpen = true;
        $this->dispatch('focus-accession-input');
    }

    public function generateUniqueCode(): void
    {
        $this->uniqueCode = 'BK-'.date('Y').'-'.strtoupper(substr(uniqid(), -5));
    }

    public function saveCopy(): void
    {
        $editing = $this->isEditing;
        $this->validate(['location' => 'required|string|max:255']);
        if (! $this->bookDetailId || ($editing && ! $this->copyId)) {
            return;
        }
        $book = app(CatalogCopyService::class)->save(auth()->user(), $editing ? $this->copyId : null, $this->bookDetailId,
            $this->only(['accessionNumber', 'uniqueCode', 'location', 'conditionId', 'status']));
        $this->dispatch('toast', message: "Physical copy '{$book->accession_number}' ".($editing ? 'updated' : 'added').' successfully.', type: 'success');
        $this->dispatch($editing ? 'copy-updated' : 'copy-added', bookDetailId: $book->book_detail_id, copyId: $book->id, isMultiple: $this->isMultiple);
        $this->dispatch('book-details-updated');
        if (! $editing) {
            $this->addedCount++;
        }
        if (! $editing && $this->isMultiple) {
            $this->accessionNumber = '';
            $this->generateUniqueCode();
            $this->resetErrorBag();
            $this->dispatch('focus-accession-input');
        } else {
            $this->close();
        }
    }

    public bool $showDeleteModal = false;

    public function confirmDelete(): void
    {
        abort_unless(auth()->user()?->can('delete', Book::class), 403);
        if ($this->copyId) {
            $this->dispatch('request-catalog-delete', type: 'copy', ids: [$this->copyId]);
        }
    }

    public function cancelDelete(): void
    {
        $this->showDeleteModal = false;
    }

    public function deleteCopy(): void
    {
        $this->confirmDelete();
    }

    #[On('catalog-deletion-completed')]
    public function closeAfterCatalogDeletion(): void
    {
        if ($this->isOpen) {
            $this->close();
        }
    }

    #[On('restore-book-copy')]
    public function restoreBookCopy($copyId = null): void
    {
        $id = is_array($copyId) ? ($copyId['copyId'] ?? $copyId['id'] ?? null) : $copyId;
        if (! $id) {
            return;
        }

        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $id, true);
        if ($book && $book->trashed()) {
            abort_unless(auth()->user()?->can('update', Book::class) || auth()->user()?->can('create', Book::class), 403);
            app(CatalogCopyService::class)->restore(auth()->user(), [$book->id]);
            $this->dispatch('toast', message: "Physical copy '{$book->accession_number}' was restored successfully.", type: 'success');
            $this->dispatch('copy-updated', bookDetailId: $book->book_detail_id, copyId: $book->id);
            $this->dispatch('book-details-updated');
        }
    }

    public function close(): void
    {
        $this->isOpen = false;
        $this->isEditing = false;
        $this->copyId = null;
        $this->showDeleteModal = false;
        $this->resetErrorBag();
        $this->dispatch('close-add-copy');
    }

    public function render()
    {
        $options = app(CatalogLookupQuery::class)->options(auth()->user());
        if (! $options['locations']) {
            $options['locations'] = ['231', 'Main Library', 'Section A', 'Section B'];
        }

        return view('livewire.components.book-manager.book-copy-modal', $options);
    }
}
