<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookType;
use App\Models\Language;
use App\Models\Publisher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CatalogEntryService
{
    public function create(?Account $actor, array $values): Book
    {
        return AuditTrail::forActor($actor, function () use ($actor, $values) {
            abort_unless($actor && ! $actor->isDeactivated() && $actor->can('create', Book::class), 403);
            $input = $this->input($values);
            $hasAuthorId = ! empty($input->authorId);
            $hasAuthorSearch = ! empty(trim($input->authorSearch));
            $hasNewNames = ! empty(trim($input->newAuthorLastName)) || ! empty(trim($input->newAuthorFirstName));

            // Validation
            $isBook = $input->catalogKind === 'book';
            $isPeriodical = in_array($input->catalogKind, ['magazine', 'journal'], true);
            $isEquipment = $input->catalogKind === 'equipment';

            Validator::make((array) $input, [
                'accessionNumber' => 'required|string|max:50|unique:books,accession_number',
                'barcode' => 'nullable|string|max:50|unique:books,code',
                'status' => 'required|in:Available,Maintenance',
                'location' => 'nullable|string|max:100',
                'dateAcquired' => 'nullable|date',

                'bookTitle' => 'required|string|max:255',
                'catalogKind' => 'required|in:book,magazine,journal,equipment',
                'dailyFine' => 'nullable|numeric|min:0|max:999999.99',
                'periodicalTitleId' => ($isPeriodical ? '' : 'exclude|').'nullable|integer|exists:book_datas,id',
                'issueVolume' => ($isPeriodical ? '' : 'exclude|').'nullable|string|max:50',
                'issueNumber' => ($isPeriodical ? 'required_without_all:issueVolume,issueLabel,issueDate' : 'exclude|nullable').'|string|max:50',
                'issueLabel' => ($isPeriodical ? '' : 'exclude|').'nullable|string|max:255',
                'issueDate' => ($isPeriodical ? '' : 'exclude|').'nullable|date',
                'issueBorrowable' => ($isPeriodical ? '' : 'exclude|').'boolean',
                'issueLoanDays' => ($isPeriodical ? '' : 'exclude|').'nullable|integer|min:1|max:3650',
                'manufacturer' => ($isEquipment ? '' : 'exclude|').'nullable|string|max:255',
                'modelNumber' => ($isEquipment ? '' : 'exclude|').'nullable|string|max:255',
                'packageContents' => ($isEquipment ? '' : 'exclude|').'nullable|string|max:3000',
                'subtitle' => 'nullable|string|max:255',
                'authorId' => ($isBook ? '' : 'exclude|').'nullable|exists:authors,id',
                'authorSearch' => ($isBook ? '' : 'exclude|').'nullable|string|max:200',
                'newAuthorLastName' => ($isBook ? '' : 'exclude|').'nullable|string|max:100',
                'newAuthorFirstName' => ($isBook ? '' : 'exclude|').'nullable|string|max:100',

                'isbn' => [($isBook ? 'nullable' : 'exclude'), 'string', 'max:255', 'regex:/^(?:-*[^-]){0,15}-*$/u'],
                'issn' => [($isPeriodical ? 'nullable' : 'exclude'), 'nullable', 'regex:/^\d{4}-?\d{3}[\dXx]$/'],
                'resourceUrl' => ['nullable', 'url:http,https', 'max:255'],
                'callNumber' => ($isBook ? 'required' : ($isEquipment ? 'exclude|nullable' : 'nullable')).'|string|max:30',
                'classification' => ($isEquipment ? 'exclude|' : '').'nullable|string|max:30',
                'publisherName' => ($isEquipment ? 'exclude|' : '').'nullable|string|max:150',
                'publicationYear' => ($isEquipment ? 'exclude|' : '').'nullable|integer|min:1000|max:'.(date('Y') + 1),
                'edition' => ($isEquipment ? 'exclude|' : '').'nullable|string|max:30',
                'pages' => ($isEquipment ? 'exclude|' : '').'nullable|integer|min:1|max:50000',

                'selectedCategories' => ($isEquipment ? 'exclude|' : '').'nullable|array',
                'selectedCategories.*' => ($isEquipment ? 'exclude|' : '').'exists:categories,id',
                'selectedLanguages' => ($isEquipment ? 'exclude|' : '').'nullable|array',
                'language' => ($isEquipment ? 'exclude|' : '').'nullable|string|max:150',
                'copyrightYear' => ($isEquipment ? 'exclude|' : '').'nullable|integer|min:1000|max:'.(date('Y') + 1),

                'bookDescription' => 'nullable|string|max:3000',
                'notes' => 'nullable|string|max:1000',
            ], [
                'accessionNumber.required' => 'The Accession Number is required.',
                'accessionNumber.unique' => 'This Accession Number is already in use.',
                'bookTitle.required' => 'The title or item name is required.',
                'callNumber.required' => 'The Call Number is required.',
                'issueNumber.required_without_all' => 'Enter a volume, issue number, issue label, or publication date.',
                'issn.regex' => 'Enter an ISSN in the format 1234-567X.',
                'isbn.regex' => 'The ISBN may not be greater than 15 characters, excluding dashes.',
            ])->validate();

            if ($isBook && ! $hasAuthorId && ! $hasAuthorSearch && ! $hasNewNames) {
                throw ValidationException::withMessages(['authorSearch' => 'The Author field is required.']);
            }
            if ($isPeriodical && $input->periodicalTitleId && ! BookData::whereHas('bookDetails', fn ($q) => $q->where('catalog_kind', $input->catalogKind))->whereKey($input->periodicalTitleId)->exists()) {
                throw ValidationException::withMessages(['periodicalTitleId' => 'Select a valid title for this item type.']);
            }

            $covers = app(CatalogCoverStorage::class);
            $preparedCover = $covers->prepare($actor, $input->coverImage);
            $oldCoverToDelete = null;
            try {
                $book = AuditTrail::transaction('Catalog entry created', function () use ($input, $preparedCover, &$oldCoverToDelete) {

                    // 1. Resolve or Create Languages
                    $languageNames = $input->catalogKind === 'equipment' ? ['Unknown'] : (! empty($input->selectedLanguages)
                        ? array_unique(array_filter(array_map('trim', $input->selectedLanguages)))
                        : [trim($input->language) ?: 'English']);

                    $languageIds = [];
                    $primaryLanguage = null;

                    foreach ($languageNames as $langName) {
                        if (! empty($langName)) {
                            $langModel = Language::firstOrCreate(['lang' => $langName]);
                            $languageIds[] = $langModel->id;
                            if (! $primaryLanguage) {
                                $primaryLanguage = $langModel;
                            }
                        }
                    }

                    if (! $primaryLanguage) {
                        $primaryLanguage = Language::firstOrCreate(['lang' => 'English']);
                        $languageIds[] = $primaryLanguage->id;
                    }

                    $input->language = implode(', ', $languageNames);

                    // 2. Create BookData
                    $existingPeriodicalTitle = in_array($input->catalogKind, ['magazine', 'journal'], true) && $input->periodicalTitleId;
                    $bookData = $existingPeriodicalTitle
                        ? BookData::whereHas('bookDetails', fn ($q) => $q->where('catalog_kind', $input->catalogKind))->lockForUpdate()->findOrFail($input->periodicalTitleId)
                        : BookData::create([
                            'book_title' => trim($input->bookTitle),
                            'subtitle' => trim($input->subtitle) ?: null,
                            'description' => trim($input->bookDescription) ?: null,
                            'note' => trim($input->notes) ?: null,
                            'language_id' => $primaryLanguage->id,
                            'copyright_year' => $input->catalogKind === 'equipment' ? null : ($input->copyrightYear ?: $input->publicationYear),
                        ]);

                    // 3. Resolve Authors
                    $authorIds = [];
                    if ($input->catalogKind === 'book' && $input->authorId) {
                        $authorIds[] = $input->authorId;
                    } elseif ($input->catalogKind === 'book') {
                        $firstName = trim($input->newAuthorFirstName);
                        $lastName = trim($input->newAuthorLastName);
                        $searchVal = trim($input->authorSearch);

                        if (empty($firstName) && empty($lastName) && ! empty($searchVal)) {
                            $parts = preg_split('/\s+/', $searchVal);
                            if (count($parts) > 1) {
                                $lastName = array_pop($parts);
                                $firstName = implode(' ', $parts);
                            } else {
                                $firstName = $searchVal;
                                $lastName = $searchVal;
                            }
                        }

                        if (! empty($firstName) || ! empty($lastName)) {
                            $existingAuthor = Author::where('first_name', $firstName ?: $lastName)
                                ->where('last_name', $lastName ?: $firstName)
                                ->first();

                            if ($existingAuthor) {
                                $authorIds[] = $existingAuthor->id;
                            } else {
                                $newAuthor = Author::create([
                                    'first_name' => $firstName ?: $lastName,
                                    'last_name' => $lastName ?: $firstName,
                                ]);
                                $authorIds[] = $newAuthor->id;
                            }
                        }
                    }

                    if (! $existingPeriodicalTitle && ! empty($authorIds)) {
                        AuditTrail::syncRelationship($bookData, 'authors', array_unique($authorIds));
                    }

                    // 4. Sync Categories
                    if ($input->catalogKind !== 'equipment' && ! $existingPeriodicalTitle && ! empty($input->selectedCategories)) {
                        AuditTrail::syncRelationship($bookData, 'categories', $input->selectedCategories);
                    }

                    // 5. Resolve Publisher
                    $pub = null;
                    if ($input->catalogKind !== 'equipment' && $input->publisherId) {
                        $pub = Publisher::find($input->publisherId);
                    }
                    if (! $pub) {
                        $pubName = $input->catalogKind === 'equipment' ? '' : trim($input->publisherName);
                        if (empty($pubName)) {
                            $pub = Publisher::firstOrCreate(['name' => $input->catalogKind === 'equipment' ? 'Unknown' : 'Independent / Unknown']);
                        } else {
                            $pub = Publisher::firstOrCreate(['name' => $pubName]);
                        }
                    }

                    if ($existingPeriodicalTitle && ($input->issueVolume !== '' || $input->issueNumber !== '' || $input->issueDate !== '' || $input->issueLabel !== '')) {
                        $duplicate = BookDetail::where('book_data_id', $bookData->id)->where('catalog_kind', $input->catalogKind)
                            ->whereHas('periodicalIssue', fn ($q) => $q->where('volume', trim($input->issueVolume) ?: null)
                                ->where('issue_number', trim($input->issueNumber) ?: null)
                                ->where('issue_label', trim($input->issueLabel) ?: null)
                                ->where('publication_date', $input->issueDate ?: null))->exists();
                        if ($duplicate) {
                            throw ValidationException::withMessages(['issueNumber' => 'This issue already exists for the selected title. Add another copy to that issue instead.']);
                        }
                    }

                    $coverPath = $preparedCover;

                    // 7. Resolve default Book Type
                    $defaultBookType = in_array($input->catalogKind, ['magazine', 'journal'], true)
                        ? BookType::firstOrCreate(['type' => ucfirst($input->catalogKind)])
                        : (BookType::first() ?? BookType::firstOrCreate(['type' => 'Book']));
                    $bookTypeId = $defaultBookType->id;

                    // 8. Create BookDetail
                    $bookDetail = BookDetail::create([
                        'book_data_id' => $bookData->id,
                        'catalog_kind' => $input->catalogKind,
                        'daily_fine' => $input->dailyFine === '' ? null : $input->dailyFine,
                        'manufacturer' => $input->catalogKind === 'equipment' ? (trim($input->manufacturer) ?: null) : null,
                        'model_number' => $input->catalogKind === 'equipment' ? (trim($input->modelNumber) ?: null) : null,
                        'package_contents' => $input->catalogKind === 'equipment' ? (trim($input->packageContents) ?: null) : null,
                        'isbn' => $input->catalogKind === 'book' ? (trim($input->isbn) ?: null) : null,
                        'issn' => in_array($input->catalogKind, ['magazine', 'journal'], true) ? (trim($input->issn) ?: null) : null,
                        'url' => trim($input->resourceUrl) ?: null,
                        'publication_year' => $input->catalogKind === 'equipment' ? null : $input->publicationYear,
                        'copyright_year' => $input->catalogKind === 'equipment' ? null : ($input->copyrightYear ?: $input->publicationYear),
                        'edition' => $input->catalogKind === 'equipment' ? null : (trim($input->edition) ?: null),
                        'pages' => $input->catalogKind === 'equipment' ? null : $input->pages,
                        'format' => $input->catalogKind === 'book' ? 'Paperback' : ucfirst($input->catalogKind),
                        'book_type_id' => $bookTypeId,
                        'call_number' => $input->catalogKind === 'equipment' ? '' : trim($input->callNumber),
                        'classification' => $input->catalogKind === 'equipment' ? null : (trim($input->classification) ?: null),
                        'publisher_id' => $pub->id,
                        'cover_image' => $coverPath,
                    ]);

                    if (in_array($input->catalogKind, ['magazine', 'journal'], true)) {
                        $bookDetail->periodicalIssue()->updateOrCreate([], [
                            'volume' => trim($input->issueVolume) ?: null,
                            'issue_number' => trim($input->issueNumber) ?: null,
                            'issue_label' => trim($input->issueLabel) ?: null,
                            'publication_date' => $input->issueDate ?: null,
                            'borrowable' => $input->issueBorrowable,
                            'loan_days' => $input->issueLoanDays ?: null,
                        ]);
                    }

                    // 9. Resolve default Book Condition
                    $condition = BookCondition::where('status', 'Good')->first()
                        ?? BookCondition::first()
                        ?? BookCondition::firstOrCreate(['status' => 'Good']);
                    $conditionId = $condition->id;

                    (new Book)->validateCopyState((int) $conditionId, strtolower($input->status));

                    // 10. Create Physical Book Copy
                    $book = Book::create([
                        'book_detail_id' => $bookDetail->id,
                        'book_condition_id' => $conditionId,
                        'accession_number' => trim($input->accessionNumber),
                        'code' => trim($input->barcode) ?: null,
                        'location' => trim($input->location) ?: null,
                        'status' => strtolower($input->status),
                        'date_acquired' => $input->dateAcquired ? Carbon::parse($input->dateAcquired)->toDateString() : Carbon::now()->toDateString(),
                    ]);

                    // 11. Sync Multiple Languages to Physical Book Copy (via language_books pivot)
                    if (! empty($languageIds)) {
                        AuditTrail::syncRelationship($book, 'languages', array_unique($languageIds));
                    }

                    return $book;

                });
            } catch (\Throwable $exception) {
                $covers->discard($preparedCover);
                $this->translateConflict($exception);
            }
            DB::afterCommit(fn () => $covers->discard($oldCoverToDelete));

            return $book;
        }, 'catalog.create');
    }

    public function update(?Account $actor, array $values): Book
    {
        return AuditTrail::forActor($actor, function () use ($actor, $values) {
            abort_unless($actor && ! $actor->isDeactivated() && $actor->can('update', Book::class), 403);
            $input = $this->input($values);
            $input->status = strtolower(trim($input->status));
            $bookCopyId = $input->bookId ?: 'NULL';
            Validator::make((array) $input, [
                'accessionNumber' => 'required|string|max:50|unique:books,accession_number,'.$bookCopyId.',id',
                'barcode' => 'nullable|string|max:50|unique:books,code,'.$bookCopyId.',id',
                'status' => 'required|in:available,borrowed,reserved,damaged,lost,maintenance',
                'location' => 'nullable|string|max:100',
                'dateAcquired' => 'nullable|date',

                'bookTitle' => 'required|string|max:255',
                'catalogKind' => 'required|in:book,magazine,journal,equipment,multimedia,periodical,specimen',
                'dailyFine' => 'nullable|numeric|min:0|max:999999.99',
                'removeExistingCover' => 'boolean',
                'bookDetailId' => 'required|integer|min:1',
                'bookId' => 'nullable|integer|min:1',
                'issueVolume' => 'nullable|string|max:50',
                'issueNumber' => 'nullable|string|max:50',
                'issueLabel' => 'nullable|string|max:255',
                'issueDate' => 'nullable|date',
                'issueBorrowable' => 'boolean',
                'issueLoanDays' => 'nullable|integer|min:1|max:3650',
                'manufacturer' => 'nullable|string|max:255',
                'modelNumber' => 'nullable|string|max:255',
                'packageContents' => 'nullable|string|max:3000',
                'subtitle' => 'nullable|string|max:255',
                'authorId' => 'nullable|exists:authors,id',
                'authorSearch' => 'nullable|string|max:200',
                'newAuthorLastName' => 'nullable|string|max:100',
                'newAuthorFirstName' => 'nullable|string|max:100',

                'isbn' => ['nullable', 'string', 'max:255', 'regex:/^(?:-*[^-]){0,15}-*$/u'],
                'issn' => ['nullable', 'regex:/^\d{4}-?\d{3}[\dXx]$/'],
                'resourceUrl' => ['nullable', 'url:http,https', 'max:255'],
                'callNumber' => ($input->catalogKind === 'book' ? 'required' : 'nullable').'|string|max:30',
                'classification' => 'nullable|string|max:30',
                'publisherName' => 'nullable|string|max:150',
                'publicationYear' => 'nullable|integer|min:1000|max:'.(date('Y') + 1),
                'edition' => 'nullable|string|max:30',
                'pages' => 'nullable|integer|min:1|max:50000',

                'selectedCategories' => 'nullable|array',
                'selectedCategories.*' => 'exists:categories,id',
                'selectedLanguages' => 'nullable|array',
                'language' => 'nullable|string|max:150',
                'copyrightYear' => 'nullable|integer|min:1000|max:'.(date('Y') + 1),

                'bookDescription' => 'nullable|string|max:3000',
                'notes' => 'nullable|string|max:1000',
            ], [
                'accessionNumber.required' => 'The Accession Number is required.',
                'accessionNumber.unique' => 'This Accession Number is already in use.',
                'bookTitle.required' => 'The Book Title is required.',
                'callNumber.required' => 'The Call Number is required.',
                'issn.regex' => 'Enter an ISSN in the format 1234-567X.',
                'isbn.regex' => 'The ISBN may not be greater than 15 characters, excluding dashes.',
            ])->validate();

            if ($input->catalogKind === 'book' && ! $input->authorId && trim($input->authorSearch) === '' && trim($input->newAuthorLastName) === '' && trim($input->newAuthorFirstName) === '') {
                throw ValidationException::withMessages(['authorSearch' => 'The Author field is required.']);
            }

            $covers = app(CatalogCoverStorage::class);
            $preparedCover = $covers->prepare($actor, $input->coverImage);
            $oldCoverToDelete = null;
            try {
                $book = AuditTrail::transaction('Catalog entry updated', function () use ($input, $preparedCover, &$oldCoverToDelete) {

                    $bookDetail = BookDetail::with(['bookData', 'books'])->lockForUpdate()->findOrFail($input->bookDetailId);
                    $bookData = $bookDetail->bookData;

                    // 1. Resolve Languages
                    $languageNames = ! empty($input->selectedLanguages)
                        ? array_unique(array_filter(array_map('trim', $input->selectedLanguages)))
                        : [trim($input->language) ?: 'English'];

                    $languageIds = [];
                    $primaryLanguage = null;

                    foreach ($languageNames as $langName) {
                        if (! empty($langName)) {
                            $langModel = Language::firstOrCreate(['lang' => $langName]);
                            $languageIds[] = $langModel->id;
                            if (! $primaryLanguage) {
                                $primaryLanguage = $langModel;
                            }
                        }
                    }

                    if (! $primaryLanguage) {
                        $primaryLanguage = Language::firstOrCreate(['lang' => 'English']);
                        $languageIds[] = $primaryLanguage->id;
                    }

                    $input->language = implode(', ', $languageNames);

                    // 2. Update BookData
                    if ($bookData) {
                        $bookData->update([
                            'book_title' => trim($input->bookTitle),
                            'subtitle' => trim($input->subtitle) ?: null,
                            'description' => trim($input->bookDescription) ?: null,
                            'note' => trim($input->notes) ?: null,
                            'language_id' => $primaryLanguage->id,
                            'copyright_year' => $input->copyrightYear ?: $input->publicationYear,
                        ]);
                    } else {
                        $bookData = BookData::create([
                            'book_title' => trim($input->bookTitle),
                            'subtitle' => trim($input->subtitle) ?: null,
                            'description' => trim($input->bookDescription) ?: null,
                            'note' => trim($input->notes) ?: null,
                            'language_id' => $primaryLanguage->id,
                            'copyright_year' => $input->copyrightYear ?: $input->publicationYear,
                        ]);
                        $bookDetail->book_data_id = $bookData->id;
                    }

                    // 3. Resolve Authors
                    $authorIds = [];
                    if ($input->authorId) {
                        $authorIds[] = $input->authorId;
                    } else {
                        $firstName = trim($input->newAuthorFirstName);
                        $lastName = trim($input->newAuthorLastName);
                        $searchVal = trim($input->authorSearch);

                        if (empty($firstName) && empty($lastName) && ! empty($searchVal)) {
                            $parts = preg_split('/\s+/', $searchVal);
                            if (count($parts) > 1) {
                                $lastName = array_pop($parts);
                                $firstName = implode(' ', $parts);
                            } else {
                                $firstName = $searchVal;
                                $lastName = $searchVal;
                            }
                        }

                        if (! empty($firstName) || ! empty($lastName)) {
                            $existingAuthor = Author::where('first_name', $firstName ?: $lastName)
                                ->where('last_name', $lastName ?: $firstName)
                                ->first();

                            if ($existingAuthor) {
                                $authorIds[] = $existingAuthor->id;
                            } else {
                                $newAuthor = Author::create([
                                    'first_name' => $firstName ?: $lastName,
                                    'last_name' => $lastName ?: $firstName,
                                ]);
                                $authorIds[] = $newAuthor->id;
                            }
                        }
                    }

                    if (! empty($authorIds)) {
                        AuditTrail::syncRelationship($bookData, 'authors', array_unique($authorIds));
                    }

                    // 4. Sync Categories
                    if (! empty($input->selectedCategories)) {
                        AuditTrail::syncRelationship($bookData, 'categories', $input->selectedCategories);
                    } else {
                        AuditTrail::syncRelationship($bookData, 'categories', []);
                    }

                    // 5. Resolve Publisher
                    $pub = null;
                    if ($input->publisherId) {
                        $pub = Publisher::find($input->publisherId);
                    }
                    if (! $pub) {
                        $pubName = trim($input->publisherName);
                        if (empty($pubName)) {
                            $pub = Publisher::firstOrCreate(['name' => 'Independent / Unknown']);
                        } else {
                            $pub = Publisher::firstOrCreate(['name' => $pubName]);
                        }
                    }

                    $oldCover = $bookDetail->cover_image;
                    $coverPath = $preparedCover ?? ($input->removeExistingCover ? null : $oldCover);
                    $oldCoverToDelete = $oldCover !== $coverPath ? $oldCover : null;

                    // 7. Update BookDetail
                    $bookDetail->update([
                        'catalog_kind' => $input->catalogKind,
                        'book_type_id' => in_array($input->catalogKind, ['magazine', 'journal'], true) ? BookType::firstOrCreate(['type' => ucfirst($input->catalogKind)])->id : $bookDetail->book_type_id,
                        'format' => in_array($input->catalogKind, ['magazine', 'journal'], true) ? ucfirst($input->catalogKind) : $bookDetail->format,
                        'daily_fine' => $input->dailyFine === '' ? null : $input->dailyFine,
                        'manufacturer' => trim($input->manufacturer) ?: null,
                        'model_number' => trim($input->modelNumber) ?: null,
                        'package_contents' => trim($input->packageContents) ?: null,
                        'isbn' => trim($input->isbn) ?: null,
                        'issn' => trim($input->issn) ?: null,
                        'url' => trim($input->resourceUrl) ?: null,
                        'publication_year' => $input->publicationYear,
                        'copyright_year' => $input->copyrightYear ?: $input->publicationYear,
                        'edition' => trim($input->edition) ?: null,
                        'pages' => $input->pages,
                        'call_number' => trim($input->callNumber),
                        'classification' => trim($input->classification) ?: null,
                        'publisher_id' => $pub->id,
                        'cover_image' => $coverPath,
                    ]);

                    if (in_array($input->catalogKind, ['magazine', 'journal'], true)) {
                        $bookDetail->periodicalIssue()->updateOrCreate([], [
                            'volume' => trim($input->issueVolume) ?: null,
                            'issue_number' => trim($input->issueNumber) ?: null,
                            'issue_label' => trim($input->issueLabel) ?: null,
                            'publication_date' => $input->issueDate ?: null,
                            'borrowable' => $input->issueBorrowable,
                            'loan_days' => $input->issueLoanDays ?: null,
                        ]);
                    }

                    // 8. Update or Create Physical Book Copy
                    $book = $input->bookId ? Book::where('book_detail_id', $bookDetail->id)->lockForUpdate()->findOrFail($input->bookId) : $bookDetail->books()->orderBy('id')->lockForUpdate()->first();
                    if ($book) {
                        abort_unless((int) $book->book_detail_id === (int) $bookDetail->id, 422);
                        $book->validateCopyState((int) $book->book_condition_id, $input->status);
                        $book->update([
                            'accession_number' => trim($input->accessionNumber),
                            'code' => trim($input->barcode) ?: null,
                            'location' => trim($input->location) ?: null,
                            'status' => strtolower($input->status),
                            'date_acquired' => $input->dateAcquired ? Carbon::parse($input->dateAcquired)->toDateString() : Carbon::now()->toDateString(),
                        ]);
                    } else {
                        $condition = BookCondition::where('status', 'Good')->first() ?? BookCondition::first();
                        (new Book)->validateCopyState((int) ($condition?->id ?? 1), $input->status);
                        $book = Book::create([
                            'book_detail_id' => $bookDetail->id,
                            'book_condition_id' => $condition ? $condition->id : 1,
                            'accession_number' => trim($input->accessionNumber),
                            'code' => trim($input->barcode) ?: null,
                            'location' => trim($input->location) ?: null,
                            'status' => strtolower($input->status),
                            'date_acquired' => $input->dateAcquired ? Carbon::parse($input->dateAcquired)->toDateString() : Carbon::now()->toDateString(),
                        ]);
                        $input->bookId = $book->id;
                    }

                    // 9. Sync Languages to Book Copy
                    if (! empty($languageIds) && $book) {
                        AuditTrail::syncRelationship($book, 'languages', array_unique($languageIds));
                    }

                    return $book;

                });
            } catch (\Throwable $exception) {
                $covers->discard($preparedCover);
                $this->translateConflict($exception);
            }
            DB::afterCommit(fn () => $covers->discard($oldCoverToDelete));

            return $book;
        }, 'catalog.update');
    }

    private function input(array $values): object
    {
        $defaults = [
            'coverImage' => null,
            'removeExistingCover' => false,
            'accessionNumber' => '',
            'authorId' => null,
            'authorSearch' => '',
            'barcode' => '',
            'bookDescription' => '',
            'bookDetailId' => null,
            'bookId' => null,
            'bookTitle' => '',
            'callNumber' => '',
            'catalogKind' => 'book',
            'classification' => '',
            'copyrightYear' => null,
            'dailyFine' => null,
            'dateAcquired' => '',
            'edition' => '',
            'isbn' => '',
            'issn' => '',
            'issueBorrowable' => true,
            'issueDate' => '',
            'issueLabel' => '',
            'issueLoanDays' => null,
            'issueNumber' => '',
            'issueVolume' => '',
            'language' => 'English',
            'location' => '',
            'manufacturer' => '',
            'modelNumber' => '',
            'newAuthorFirstName' => '',
            'newAuthorLastName' => '',
            'notes' => '',
            'packageContents' => '',
            'pages' => null,
            'periodicalTitleId' => null,
            'publicationYear' => null,
            'publisherId' => null,
            'publisherName' => '',
            'resourceUrl' => '',
            'selectedCategories' => [],
            'selectedLanguages' => ['English'],
            'status' => 'Available',
            'subtitle' => '',
        ];

        return (object) array_replace($defaults, array_intersect_key($values, $defaults));
    }

    private function translateConflict(\Throwable $exception): never
    {
        DatabaseConflicts::rethrow($exception, ['accession_number' => 'accessionNumber', 'books_code' => 'barcode', 'books.code' => 'barcode']);
    }
}
