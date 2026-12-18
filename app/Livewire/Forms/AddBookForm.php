<?php

namespace App\Livewire\Forms;

use App\Models\Book;
use App\Models\Language;
use App\Queries\CatalogLookupQuery;
use App\Services\CatalogCoverStorage;
use App\Services\CatalogEntryService;
use App\Services\CatalogMetadata;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AddBookForm extends Component
{
    use OpenLibraryLookup, WithFileUploads;

    // 1. Initial Physical Copy
    public string $accessionNumber = '';

    public string $barcode = '';

    public string $status = 'Available';

    public string $location = '';

    public string $dateAcquired = '';

    // 2. Book Cover (Managed via UploadBookCoverImage subcomponent or OpenLibrary retrieval)
    public $coverImage = null;          // Livewire temporary upload object or saved file name

    // 3. Bibliographic Information
    public string $bookTitle = '';

    public string $catalogKind = 'book';

    public ?int $periodicalTitleId = null;

    public string $issueVolume = '';

    public string $issueNumber = '';

    public string $issueLabel = '';

    public string $issueDate = '';

    public bool $issueBorrowable = true;

    public $issueLoanDays = null;

    public $dailyFine = null;

    public string $manufacturer = '';

    public string $modelNumber = '';

    public string $packageContents = '';

    public string $subtitle = '';

    // Authors
    public ?int $authorId = null;

    public string $authorSearch = '';

    public string $selectedAuthorName = '';

    public string $newAuthorLastName = '';

    public string $newAuthorFirstName = '';

    public bool $showManualAuthor = false;

    // Identifiers & Publication
    public string $isbn = '';

    public string $issn = '';

    public string $resourceUrl = '';

    public string $callNumber = '';

    public string $classification = '';

    public ?int $publisherId = null;

    public string $publisherName = '';

    public string $selectedPublisherName = '';

    public ?int $publicationYear = null;

    public string $edition = '';

    public ?int $pages = null;

    // Categories & Language
    public array $selectedCategories = [];

    public array $selectedLanguages = ['English'];

    public string $language = 'English';

    public ?int $copyrightYear = null;

    // Descriptions
    public string $bookDescription = '';

    public string $notes = '';

    // Alerts
    public string $errorMessage = '';

    public string $successMessage = '';

    public function mount()
    {
        if (! auth()->user()?->can('create', Book::class)) {
            abort(403, 'Unauthorized action. You do not have permission to add catalog books.');
        }

        $this->dateAcquired = Carbon::now()->format('Y-m-d');
        if (empty($this->selectedLanguages)) {
            $this->selectedLanguages = ! empty($this->language) ? [$this->language] : ['English'];
        }
    }

    public function updatedPeriodicalTitleId($value): void
    {
        if (! $value || ! in_array($this->catalogKind, ['magazine', 'journal'], true)) {
            return;
        }
        $detail = app(CatalogLookupQuery::class)->periodical(auth()->user(), (int) $value, $this->catalogKind);
        if ($detail?->bookData) {
            $this->bookTitle = $detail->bookData->book_title;
            $this->issn = $detail->issn ?? '';
            $this->resourceUrl = $detail->url ?? '';
            $this->callNumber = $detail->call_number ?? '';
            $this->classification = $detail->classification ?? '';
            $this->publisherId = $detail->publisher_id;
            $this->publisherName = $detail->publisher?->name ?? '';
            $this->selectedPublisherName = $this->publisherName;
        }
    }

    public function generateBarcode()
    {
        $prefix = $this->catalogKind === 'book' ? 'BK' : 'AST';
        $this->barcode = $prefix.'-'.date('Y').'-'.strtoupper(substr(uniqid(), -5));
        $this->dispatch('toast', message: 'Barcode generated: '.$this->barcode, type: 'info');
    }

    public function updatedCatalogKind(string $value): void
    {
        $this->periodicalTitleId = null;
        $this->reset('issueVolume', 'issueNumber', 'issueLabel', 'issueDate', 'issueBorrowable', 'issueLoanDays', 'manufacturer', 'modelNumber', 'packageContents');
        $this->resetErrorBag();
        if ($value === 'book') {
            return;
        }

        $this->isbn = '';
        $this->issn = '';
        $this->authorId = null;
        $this->authorSearch = '';
        $this->selectedAuthorName = '';
        $this->newAuthorLastName = '';
        $this->newAuthorFirstName = '';
        $this->publisherId = null;
        $this->publisherName = '';
        $this->selectedPublisherName = '';
        $this->callNumber = '';
        $this->classification = '';
        $this->publicationYear = null;
        $this->copyrightYear = null;
        $this->edition = '';
        $this->pages = null;
        $this->selectedCategories = [];
    }

    public function selectAuthor(int $id, string $name)
    {
        $this->authorId = $id;
        $this->selectedAuthorName = $name;
        $this->authorSearch = $name;
        $this->newAuthorLastName = '';
        $this->newAuthorFirstName = '';
        $this->resetErrorBag('authorSearch');
    }

    public function clearAuthor()
    {
        $this->authorId = null;
        $this->selectedAuthorName = '';
        $this->authorSearch = '';
        $this->newAuthorLastName = '';
        $this->newAuthorFirstName = '';
    }

    public function toggleManualAuthor()
    {
        $this->showManualAuthor = ! $this->showManualAuthor;
    }

    #[On('publisher-selected')]
    public function selectPublisher(?int $id = null, string $name = '')
    {
        $this->publisherId = $id;
        $this->selectedPublisherName = $name;
        $this->publisherName = $name;
        $this->resetErrorBag('publisherName');
        $this->dispatch('publisher-auto-filled', id: $id, name: $name);
    }

    #[On('publisher-cleared')]
    public function clearPublisher()
    {
        $this->publisherId = null;
        $this->selectedPublisherName = '';
        $this->publisherName = '';
    }

    public function updatedSelectedLanguages(): void
    {
        $this->language = implode(', ', $this->selectedLanguages);
    }

    public ?int $autoDetectedCategoryId = null;

    public function updatedCallNumber($value): void
    {
        $this->autoTriggerCategory($value ?: $this->classification);
    }

    public function updatedClassification($value): void
    {
        $this->autoTriggerCategory($value ?: $this->callNumber);
    }

    public function createAndSelectCategory(string $name): array
    {
        $record = app(CatalogMetadata::class)->create(auth()->user(), 'category', $name);
        if ($record && ! in_array($record['id'], $this->selectedCategories)) {
            $this->selectedCategories[] = $record['id'];
        }

        return $record;
    }

    public function createAndSelectLanguage(string $name): array
    {
        $record = app(CatalogMetadata::class)->create(auth()->user(), 'language', $name);
        if ($record && ! in_array($record['name'], $this->selectedLanguages)) {
            $this->selectedLanguages[] = $record['name'];
        }
        $this->language = implode(', ', $this->selectedLanguages);

        return $record;
    }

    public function updatedCoverImage(): void
    {
        if (! is_string($this->coverImage)) {
            app(CatalogCoverStorage::class)->validateUpload($this->coverImage);
        }
    }

    public function removeCoverImage(): void
    {
        $this->coverImage = null;
        $this->retrievedCoverUrl = null;
        $this->resetErrorBag('coverImage');
        $this->dispatch('cover-image-removed');
    }

    public bool $showFeedback = false;

    public function submit(): void
    {
        if ($this->successMessage !== '') {
            return;
        }

        try {
            $this->save();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());
        }

        $this->showFeedback = $this->successMessage !== '' || $this->errorMessage !== '' || $this->getErrorBag()->any();
    }

    public function save()
    {
        $this->errorMessage = '';
        $this->resetErrorBag();
        try {
            app(CatalogEntryService::class)->create(auth()->user(), $this->only(['coverImage', 'accessionNumber', 'authorId', 'authorSearch', 'barcode', 'bookDescription', 'bookTitle', 'callNumber', 'catalogKind', 'classification', 'copyrightYear', 'dailyFine', 'dateAcquired', 'edition', 'isbn', 'issn', 'issueBorrowable', 'issueDate', 'issueLabel', 'issueLoanDays', 'issueNumber', 'issueVolume', 'language', 'location', 'manufacturer', 'modelNumber', 'newAuthorFirstName', 'newAuthorLastName', 'notes', 'packageContents', 'pages', 'periodicalTitleId', 'publicationYear', 'publisherId', 'publisherName', 'resourceUrl', 'selectedCategories', 'selectedLanguages', 'status', 'subtitle']));
            $this->successMessage = 'Catalog item "'.$this->bookTitle.'" registered successfully.';
        } catch (ValidationException $exception) {
            $this->errorMessage = 'Please review and fix the highlighted fields before submitting.';
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'The catalog item could not be saved. Please try again or contact the system administrator.';
        }
    }

    /**
     * Self-healing helper for Postgres primary key sequences
     */
    protected function parseSizeToKilobytes($size): int
    {
        if (is_numeric($size)) {
            return (int) $size;
        }
        $size = strtoupper(trim((string) $size));
        if (str_ends_with($size, 'MB')) {
            return (int) rtrim($size, 'MB') * 1024;
        }
        if (str_ends_with($size, 'KB')) {
            return (int) rtrim($size, 'KB');
        }
        if (str_ends_with($size, 'GB')) {
            return (int) rtrim($size, 'GB') * 1024 * 1024;
        }

        return 5120;
    }

    public function render()
    {
        return view('livewire.forms.add-book-form', app(CatalogLookupQuery::class)->options(auth()->user(), $this->catalogKind));
    }
}
