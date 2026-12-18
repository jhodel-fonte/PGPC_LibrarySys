<?php

namespace App\Livewire\Forms;

use App\Models\Book;
use App\Models\BookDetail;
use App\Models\Language;
use App\Models\Publisher;
use App\Queries\CatalogLookupQuery;
use App\Services\CatalogCoverStorage;
use App\Services\CatalogEntryService;
use App\Services\CatalogMetadata;
use App\Services\EmployeeRoleService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EditBookForm extends Component
{
    use OpenLibraryLookup, WithFileUploads;

    public int $bookDetailId;

    public ?int $bookId = null;

    // 1. Physical Copy
    public string $accessionNumber = '';

    public string $barcode = '';

    public string $status = 'Available';

    public string $location = '';

    public string $dateAcquired = '';

    // 2. Book Cover
    public $coverImage = null;          // Livewire temporary upload object

    public ?string $existingCoverUrl = null;

    public ?string $existingCoverImage = null;

    public bool $removeExistingCover = false;

    // 3. Bibliographic Information
    public string $bookTitle = '';

    public string $catalogKind = 'book';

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

    public ?int $autoDetectedCategoryId = null;

    public function mount($id)
    {
        if (! auth()->user()?->can('update', Book::class)) {
            abort(403, 'Unauthorized action. You do not have permission to edit catalog books.');
        }

        // Find BookDetail or Book
        $lookup = app(CatalogLookupQuery::class);
        $bookDetail = $lookup->detail(auth()->user(), (int) $id);
        if (! $bookDetail) {
            $book = $lookup->copy(auth()->user(), (int) $id);
            if ($book) {
                $bookDetail = $book->bookDetail;
                $this->bookId = $book->id;
            }
        }

        if (! $bookDetail) {
            $prefix = request()->is('librarian*') ? 'librarian.' : 'admin.';

            return redirect()->route($prefix.'book-management.index');
        }

        $this->bookDetailId = $bookDetail->id;
        $bookData = $bookDetail->bookData;

        // 1. Physical Copy Data
        $primaryBook = $this->bookId ? $lookup->copy(auth()->user(), $this->bookId) : $bookDetail->books->first();
        if ($primaryBook) {
            $this->bookId = $primaryBook->id;
            $this->accessionNumber = $primaryBook->accession_number ?? '';
            $this->barcode = $primaryBook->code ?? '';
            $this->status = ucfirst($primaryBook->status ?? 'Available');
            $this->location = $primaryBook->location ?? '';
            $this->dateAcquired = $primaryBook->date_acquired ? Carbon::parse($primaryBook->date_acquired)->format('Y-m-d') : Carbon::now()->format('Y-m-d');

            $bookLangs = $primaryBook->languages->pluck('lang')->toArray();
            if (! empty($bookLangs)) {
                $this->selectedLanguages = $bookLangs;
            }
        } else {
            $this->dateAcquired = Carbon::now()->format('Y-m-d');
        }

        // 2. Languages fallback
        if (empty($this->selectedLanguages) && $bookData && $bookData->language) {
            $this->selectedLanguages = [$bookData->language->lang];
        }
        if (empty($this->selectedLanguages)) {
            $this->selectedLanguages = ['English'];
        }
        $this->language = implode(', ', $this->selectedLanguages);

        // 3. Book Cover
        $this->existingCoverImage = $bookDetail->cover_image;
        $this->existingCoverUrl = $bookDetail->cover_url;

        // 4. Bibliographic Data
        if ($bookData) {
            $this->bookTitle = $bookData->book_title ?? '';
            $this->subtitle = $bookData->subtitle ?? '';
            $this->bookDescription = $bookData->description ?? '';
            $this->notes = $bookData->note ?? '';
            $this->copyrightYear = $bookData->copyright_year;

            // Authors
            $primaryAuthor = $bookData->authors->first();
            if ($primaryAuthor) {
                $this->authorId = $primaryAuthor->id;
                $this->authorSearch = trim($primaryAuthor->first_name.' '.$primaryAuthor->last_name);
                $this->selectedAuthorName = $this->authorSearch;
            }

            // Categories
            $this->selectedCategories = $bookData->categories->pluck('id')->toArray();
        }

        // 5. Identifiers & Publication
        $this->isbn = $bookDetail->isbn ?? '';
        $this->catalogKind = $bookDetail->catalog_kind ?? 'book';
        $this->dailyFine = $bookDetail->daily_fine;
        $issue = $bookDetail->periodicalIssue;
        $this->issueVolume = $issue?->volume ?? '';
        $this->issueNumber = $issue?->issue_number ?? '';
        $this->issueLabel = $issue?->issue_label ?? '';
        $this->issueDate = $issue?->publication_date?->format('Y-m-d') ?? '';
        $this->issueBorrowable = $issue?->borrowable ?? true;
        $this->issueLoanDays = $issue?->loan_days;
        $this->manufacturer = $bookDetail->manufacturer ?? '';
        $this->modelNumber = $bookDetail->model_number ?? '';
        $this->packageContents = $bookDetail->package_contents ?? '';
        $this->issn = $bookDetail->issn ?? '';
        $this->resourceUrl = $bookDetail->url ?? '';
        $this->callNumber = $bookDetail->call_number ?? '';
        $this->classification = $bookDetail->classification ?? '';
        $this->publicationYear = $bookDetail->publication_year;
        if (! $this->copyrightYear) {
            $this->copyrightYear = $bookDetail->copyright_year;
        }
        $this->edition = $bookDetail->edition ?? '';
        $this->pages = $bookDetail->pages;

        // 6. Publisher
        if ($bookDetail->publisher) {
            $this->publisherId = $bookDetail->publisher->id;
            $this->publisherName = $bookDetail->publisher->name;
            $this->selectedPublisherName = $bookDetail->publisher->name;
        }

        $autofill = session()->get('open_library_autofill');
        if (($autofill['detail_id'] ?? null) === $this->bookDetailId) {
            session()->forget('open_library_autofill');
            $this->fillFromIsbn($autofill['isbn'], $autofill['data']);
        }
    }

    public function generateBarcode(): void
    {
        $this->barcode = 'BK-'.date('Y').'-'.strtoupper(substr(uniqid(), -5));
        $this->dispatch('toast', message: 'Barcode generated: '.$this->barcode, type: 'info');
    }

    public function selectAuthor(int $id, string $name): void
    {
        $this->authorId = $id;
        $this->selectedAuthorName = $name;
        $this->authorSearch = $name;
        $this->newAuthorLastName = '';
        $this->newAuthorFirstName = '';
        $this->resetErrorBag('authorSearch');
    }

    public function clearAuthor(): void
    {
        $this->authorId = null;
        $this->selectedAuthorName = '';
        $this->authorSearch = '';
        $this->newAuthorLastName = '';
        $this->newAuthorFirstName = '';
    }

    public function toggleManualAuthor(): void
    {
        $this->showManualAuthor = ! $this->showManualAuthor;
    }

    #[On('publisher-selected')]
    public function selectPublisher(?int $id = null, string $name = ''): void
    {
        $this->publisherId = $id;
        $this->selectedPublisherName = $name;
        $this->publisherName = $name;
        $this->resetErrorBag('publisherName');
        $this->dispatch('publisher-auto-filled', id: $id, name: $name);
    }

    #[On('publisher-cleared')]
    public function clearPublisher(): void
    {
        $this->publisherId = null;
        $this->selectedPublisherName = '';
        $this->publisherName = '';
    }

    public function updatedSelectedLanguages(): void
    {
        $this->language = implode(', ', $this->selectedLanguages);
    }

    public function updatedCallNumber($value): void
    {
        $newCategoryId = null;
        if (preg_match('/^([a-zA-Z]{1,3})\s*\d+/', trim((string) $value), $matches)) {
            $code = strtoupper($matches[1]);
            $category = app(CatalogLookupQuery::class)->categoryByCode(auth()->user(), $code);
            if ($category) {
                $newCategoryId = $category->id;
            }
        }

        if ($this->autoDetectedCategoryId && (int) $this->autoDetectedCategoryId !== (int) $newCategoryId) {
            $this->selectedCategories = array_values(array_filter(
                $this->selectedCategories,
                fn ($id) => (int) $id !== (int) $this->autoDetectedCategoryId
            ));
            $this->autoDetectedCategoryId = null;
        }

        if ($newCategoryId && ! in_array($newCategoryId, $this->selectedCategories)) {
            $this->selectedCategories[] = $newCategoryId;
            $this->autoDetectedCategoryId = $newCategoryId;
        }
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
        $this->resetErrorBag('coverImage');
    }

    public function save()
    {
        $this->errorMessage = '';
        $this->resetErrorBag();
        try {
            $book = app(CatalogEntryService::class)->update(auth()->user(), $this->only(['removeExistingCover', 'coverImage', 'accessionNumber', 'authorId', 'authorSearch', 'barcode', 'bookDescription', 'bookDetailId', 'bookId', 'bookTitle', 'callNumber', 'catalogKind', 'classification', 'copyrightYear', 'dailyFine', 'dateAcquired', 'edition', 'isbn', 'issn', 'issueBorrowable', 'issueDate', 'issueLabel', 'issueLoanDays', 'issueNumber', 'issueVolume', 'language', 'location', 'manufacturer', 'modelNumber', 'newAuthorFirstName', 'newAuthorLastName', 'notes', 'packageContents', 'pages', 'publicationYear', 'publisherId', 'publisherName', 'resourceUrl', 'selectedCategories', 'selectedLanguages', 'status', 'subtitle']));
            $this->bookId = $book->id;
            session()->flash('successMessage', 'Book "'.$this->bookTitle.'" updated successfully.');
            $this->dispatch('toast', message: 'Book updated successfully.', type: 'success');

            return redirect()->route(EmployeeRoleService::getRoutePrefix().'book-management.index');
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->dispatch('open-modal', title: 'Unable to save changes', message: $exception->validator->errors()->first(), type: 'error', options: ['showCancelButton' => false, 'confirmButtonText' => 'OK']);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'The catalog item could not be updated. Please try again.';
            $this->dispatch('open-modal', title: 'Unable to save changes', message: $this->errorMessage, type: 'error', options: ['showCancelButton' => false, 'confirmButtonText' => 'OK']);
        }
    }

    private function parseSizeToKilobytes(string $sizeStr): int
    {
        $sizeStr = trim($sizeStr);
        $num = (int) $sizeStr;
        $unit = strtoupper(substr($sizeStr, -2));

        if ($unit === 'MB') {
            return $num * 1024;
        } elseif ($unit === 'KB') {
            return $num;
        } elseif (str_ends_with(strtoupper($sizeStr), 'M')) {
            return $num * 1024;
        } elseif (str_ends_with(strtoupper($sizeStr), 'K')) {
            return $num;
        }

        return 5120; // 5MB default
    }

    public function render()
    {
        return view('livewire.forms.edit-book-form');
    }
}
