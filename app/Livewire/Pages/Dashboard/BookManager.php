<?php

namespace App\Livewire\Pages\Dashboard;

use App\Jobs\ExportSpreadsheet;
use App\Models\Book;
use App\Queries\CatalogListQuery;
use App\Queries\CatalogLookupQuery;
use App\Services\CatalogCopyService;
use App\Services\EmployeeRoleService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'Book Management'])]
class BookManager extends Component
{
    use WithPagination;

    // Search & Tabs
    public $search = '';

    public $inventoryView = 'Titles'; // Titles, Copies

    public string $catalogFilter = 'all';

    public $activeTab = 'All Copies'; // All Copies, Available, Borrowed, Damaged/Lost

    public $perPage = 10;

    // Sorting
    public array $sort = [
        'column' => 'id',
        'direction' => 'desc',
    ];

    // Multi-Selection (Bulk Actions)
    public array $selectedCopies = [];

    public bool $selectAll = false;

    // Filter Options
    public $filterLocation = '';

    public $filterCondition = '';

    public $filterStatus = '';

    public $filterAuthor = '';

    public $filterYear = '';

    public bool $showFilterDropdown = false;

    // Edit single copy form properties
    public $editingBookId = null;

    public $editAccessionNumber = '';

    public $editCode = '';

    public $editLocation = '';

    public $editConditionId = '';

    public $editStatus = 'available';

    public $showEditModal = false;

    // Bulk Modals
    public $showBulkLocationModal = false;

    public $bulkLocation = '';

    public $showBulkConditionModal = false;

    public $bulkConditionId = '';

    // View Details Modal
    public $showDetailsModal = false;

    public $viewingBookId = null;

    protected function rules(): array
    {
        return ['editCode' => 'nullable|string|max:255', 'editLocation' => 'nullable|string|max:100', 'editConditionId' => 'required|integer|min:1', 'editStatus' => 'required|string|in:available,borrowed,reserved,damaged,lost,maintenance'];
    }

    public function mount(): void
    {
        $searchParam = request()->query('search');
        if (! empty($searchParam)) {
            $this->search = trim($searchParam);
        }

        $detailId = request()->query('detail');
        if (! empty($detailId)) {
            $this->dispatch('open-book-details', id: (int) $detailId);
        }
    }

    public function updatedSearch()
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedCatalogFilter(): void
    {
        if (! in_array($this->catalogFilter, ['all', 'books', 'physical', 'magazine', 'journal'], true)) {
            $this->catalogFilter = 'all';
        }

        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedPerPage()
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function setTab($tab)
    {
        if ($tab === 'Deleted' && ! EmployeeRoleService::isAdmin()) {
            $tab = 'All Copies';
        }
        $this->activeTab = $tab;
        $this->resetPage();
        $this->clearSelection();
    }

    public function setInventoryView($view)
    {
        if (! in_array($view, ['Titles', 'Copies'], true)) {
            return;
        }

        $this->inventoryView = $view;
        $this->sort = [
            'column' => $view === 'Titles' ? 'book_title' : 'id',
            'direction' => $view === 'Titles' ? 'asc' : 'desc',
        ];
        $this->resetPage();
        $this->clearSelection();
    }

    public function getHeadersProperty()
    {
        return [
            ['index' => 'details', 'label' => 'Title', 'sortable' => true],
            ['index' => 'accession', 'label' => 'Accession No.', 'sortable' => true],
            ['index' => 'code', 'label' => 'Unique Code', 'sortable' => true],
            ['index' => 'location', 'label' => 'Location', 'sortable' => true],
            ['index' => 'condition', 'label' => 'Condition', 'sortable' => true],
            ['index' => 'status', 'label' => 'Status', 'sortable' => true],
            ['index' => 'fine', 'label' => 'Overdue fine / day', 'sortable' => false],
            ['index' => 'actions', 'label' => 'Actions', 'sortable' => false, 'align' => 'right'],
        ];
    }

    public function sortBy($column)
    {
        $resolvedCol = match ($column) {
            'details' => 'book_title',
            'accession' => 'accession_number',
            default => $column
        };

        if ($this->sort['column'] === $resolvedCol) {
            $this->sort['direction'] = $this->sort['direction'] === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort['column'] = $resolvedCol;
            $this->sort['direction'] = 'asc';
        }
    }

    // Selection Handling
    public function updatedSelectAll($value)
    {
        if ($value) {
            $currentPageIds = $this->getCurrentPageBookIds();
            $this->selectedCopies = array_map('strval', $currentPageIds);
        } else {
            $this->selectedCopies = [];
        }
    }

    public function clearSelection()
    {
        $this->selectedCopies = [];
        $this->selectAll = false;
    }

    public function getActiveFilterCountProperty(): int
    {
        $count = 0;
        if (! empty($this->filterLocation)) {
            $count++;
        }
        if (! empty($this->filterCondition)) {
            $count++;
        }
        if (! empty($this->filterStatus)) {
            $count++;
        }
        if (! empty($this->filterAuthor)) {
            $count++;
        }
        if (! empty($this->filterYear)) {
            $count++;
        }

        return $count;
    }

    public function clearFilters()
    {
        $this->filterLocation = '';
        $this->filterCondition = '';
        $this->filterStatus = '';
        $this->filterAuthor = '';
        $this->filterYear = '';
        $this->resetPage();
        $this->clearSelection();
    }

    public function applyFilters()
    {
        $this->resetPage();
        $this->clearSelection();
    }

    // Single Edit Modal
    public function editCopy($bookId)
    {
        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $bookId);
        if ($book) {
            $this->editingBookId = $book->id;
            $this->editAccessionNumber = $book->accession_number;
            $this->editCode = $book->code ?? '';
            $this->editLocation = $book->location ?? '';
            $this->editConditionId = $book->book_condition_id;
            $this->editStatus = $book->status;
            $this->showEditModal = true;
        }
    }

    public function generateEditCode(): void
    {
        $this->editCode = 'BK-'.date('Y').'-'.strtoupper(substr(uniqid(), -5));
    }

    public function closeEditModal()
    {
        $this->showEditModal = false;
        $this->editingBookId = null;
        $this->editAccessionNumber = '';
        $this->editCode = '';
        $this->editLocation = '';
        $this->editConditionId = '';
        $this->editStatus = 'available';
    }

    public function saveCopy()
    {
        $copy = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $this->editingBookId) ?? abort(404);
        try {
            $book = app(CatalogCopyService::class)->save(auth()->user(), $copy->id, $copy->book_detail_id, [
                'accessionNumber' => $copy->accession_number, 'uniqueCode' => $this->editCode,
                'location' => $this->editLocation, 'conditionId' => $this->editConditionId, 'status' => $this->editStatus,
            ]);
        } catch (ValidationException $exception) {
            $map = ['uniqueCode' => 'editCode', 'location' => 'editLocation', 'conditionId' => 'editConditionId', 'status' => 'editStatus'];
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$map[$field] ?? $field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
        $this->dispatch('toast', message: 'Book copy "'.$book->accession_number.'" updated successfully.', type: 'success');
        $this->closeEditModal();
    }

    public function markCondition($bookId, $conditionId)
    {
        app(CatalogCopyService::class)->changeCondition(auth()->user(), [(int) $bookId], (int) $conditionId);
        $this->dispatch('toast', message: 'Copy condition updated.', type: 'info');
    }

    public function deleteCopy($bookId): void
    {
        abort_unless(auth()->user()?->can('delete', Book::class), 403);
        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $bookId) ?? abort(404);
        $type = $this->inventoryView === 'Titles' ? 'title' : 'copy';
        $this->dispatch('request-catalog-delete', type: $type, ids: [$type === 'title' ? $book->book_detail_id : $book->id]);
    }

    public function deleteIssue(int $bookId): void
    {
        abort_unless(auth()->user()?->can('delete', Book::class), 403);
        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $bookId) ?? abort(404);
        abort_unless(in_array($book->bookDetail?->catalog_kind, ['magazine', 'journal'], true), 422);
        $this->dispatch('request-catalog-delete', type: 'issue', ids: [$book->book_detail_id]);
    }

    #[On('restore-book-copy')]
    public function restoreBookCopy($copyId = null): void
    {
        $id = is_array($copyId) ? ($copyId['copyId'] ?? $copyId['id'] ?? null) : $copyId;
        if (! $id) {
            return;
        }

        if (! auth()->user()?->can('update', Book::class) && ! auth()->user()?->can('create', Book::class)) {
            $this->dispatch('toast', message: 'Unauthorized action to restore book copy.', type: 'error');

            return;
        }

        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $id, true);
        if ($book && $book->trashed()) {
            app(CatalogCopyService::class)->restore(auth()->user(), [$book->id]);
            $this->dispatch('toast', message: 'Book copy "'.$book->accession_number.'" was restored successfully.', type: 'success');
            $this->dispatch('copy-updated', bookDetailId: $book->book_detail_id, copyId: $book->id);
            $this->dispatch('book-details-updated');
        }
    }

    // View Details Modal
    public function viewDetails($bookId)
    {
        $book = app(CatalogLookupQuery::class)->copy(auth()->user(), (int) $bookId);
        $this->dispatch('open-book-details', id: $book?->book_detail_id ?? $bookId, bookId: $bookId);
    }

    public function closeDetailsModal()
    {
        $this->showDetailsModal = false;
        $this->viewingBookId = null;
    }

    // Bulk Operations
    public function openBulkLocationModal()
    {
        if (empty($this->selectedCopies)) {
            return;
        }
        $this->bulkLocation = '';
        $this->showBulkLocationModal = true;
    }

    public function saveBulkLocation()
    {
        if (! $this->selectedCopies) {
            return;
        }
        $count = app(CatalogCopyService::class)->relocate(auth()->user(), $this->selectedCopies, $this->bulkLocation);
        $this->dispatch('toast', message: "Updated location for {$count} copies.", type: 'success');
        $this->showBulkLocationModal = false;
        $this->clearSelection();
    }

    public function openBulkConditionModal()
    {
        if (empty($this->selectedCopies)) {
            return;
        }
        $this->bulkConditionId = '';
        $this->showBulkConditionModal = true;
    }

    public function saveBulkCondition()
    {
        if (! $this->selectedCopies || ! $this->bulkConditionId) {
            return;
        }
        try {
            $count = app(CatalogCopyService::class)->changeCondition(auth()->user(), $this->selectedCopies, (int) $this->bulkConditionId);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['bulkConditionId' => $exception->validator->errors()->first()]);
        }
        $this->dispatch('toast', message: "Updated condition for {$count} copies.", type: 'success');
        $this->showBulkConditionModal = false;
        $this->clearSelection();
    }

    public function bulkDelete(): void
    {
        abort_unless(auth()->user()?->can('delete', Book::class), 403);
        $copies = app(CatalogLookupQuery::class)->copies(auth()->user(), $this->selectedCopies);
        $type = $this->inventoryView === 'Titles' ? 'title' : 'copy';
        $ids = $copies->pluck($type === 'title' ? 'book_detail_id' : 'id')->unique()->values()->all();
        if ($ids) {
            $this->dispatch('request-catalog-delete', type: $type, ids: $ids);
        }
    }

    #[On('catalog-deletion-completed')]
    public function afterCatalogDeletion(): void
    {
        $this->clearSelection();
    }

    public function bulkRestore(): void
    {
        if (empty($this->selectedCopies)) {
            return;
        }

        if (! auth()->user()?->can('update', Book::class) && ! auth()->user()?->can('create', Book::class)) {
            $this->dispatch('toast', message: 'Unauthorized action to restore book copies.', type: 'error');

            return;
        }

        $count = app(CatalogCopyService::class)->restore(auth()->user(), $this->selectedCopies)->count();
        if ($count > 0) {
            $this->dispatch('toast', message: "Restored {$count} book copies successfully.", type: 'success');
            $this->dispatch('book-details-updated');
        }

        $this->clearSelection();
    }

    #[On('restore-book-copies')]
    public function restoreBookCopies($copyIds = null): void
    {
        $ids = is_array($copyIds) && isset($copyIds['copyIds']) ? $copyIds['copyIds'] : (array) $copyIds;
        if (empty($ids)) {
            return;
        }

        if (! auth()->user()?->can('update', Book::class) && ! auth()->user()?->can('create', Book::class)) {
            $this->dispatch('toast', message: 'Unauthorized action to restore book copies.', type: 'error');

            return;
        }

        $count = app(CatalogCopyService::class)->restore(auth()->user(), $ids)->count();
        if ($count > 0) {
            $this->dispatch('toast', message: "Restored {$count} book copies successfully.", type: 'success');
            $this->dispatch('book-details-updated');
        }
    }

    public function exportExcel(): void
    {
        abort_unless(auth()->user()?->can('viewAny', Book::class), 403);
        ExportSpreadsheet::queueFor(auth()->user(), 'catalog', ['search' => $this->search, 'inventoryView' => $this->inventoryView, 'catalogFilter' => $this->catalogFilter, 'activeTab' => $this->activeTab, 'sort' => $this->sort, 'filterLocation' => $this->filterLocation, 'filterCondition' => $this->filterCondition, 'filterStatus' => $this->filterStatus, 'filterAuthor' => $this->filterAuthor, 'filterYear' => $this->filterYear]);
        $this->dispatch('export-queued');
        $this->dispatch('notifications-updated');
        $this->dispatch('toast', message: 'Excel export queued. Track it in notifications.', type: 'success');
    }

    public function exportSheets(): array
    {
        return $this->readQuery()->exportSheets();
    }

    protected function getCurrentPageBookIds(): array
    {
        return $this->readQuery()->pageIds();
    }

    public function render()
    {
        return view('livewire.pages.dashboard.book-manager', $this->readQuery()->data());
    }

    private function readQuery(): CatalogListQuery
    {
        return new CatalogListQuery(auth()->user(), $this->only(['search', 'inventoryView', 'catalogFilter', 'activeTab', 'perPage', 'sort', 'filterLocation', 'filterCondition', 'filterStatus', 'filterAuthor', 'filterYear', 'viewingBookId']));
    }
}
