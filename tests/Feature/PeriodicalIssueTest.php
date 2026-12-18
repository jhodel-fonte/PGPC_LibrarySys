<?php

namespace Tests\Feature;

use App\Livewire\Forms\AddBookForm;
use App\Livewire\Pages\Dashboard\BookManager;
use App\Models\Account;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BookType;
use App\Models\Language;
use App\Models\Publisher;
use App\Queries\CatalogListQuery;
use App\Services\CatalogDeletionService;
use App\Services\ExtractMarcData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PeriodicalIssueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(Account::whereHas('librarian')->firstOrFail());
    }

    public function test_public_periodical_issues_share_a_title_and_keep_separate_policies(): void
    {
        $title = BookData::create(['book_title' => 'Library Journal', 'language_id' => Language::query()->value('id')]);
        $attributes = ['book_data_id' => $title->id, 'catalog_kind' => 'journal', 'format' => 'Journal', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => Publisher::query()->value('id')];
        $first = BookDetail::create($attributes);
        $second = BookDetail::create($attributes);
        $first->periodicalIssue()->create(['volume' => '1', 'issue_number' => '1', 'borrowable' => false]);
        $second->periodicalIssue()->create(['volume' => '1', 'issue_number' => '2', 'borrowable' => true, 'loan_days' => 7]);

        $this->assertCount(2, $title->bookDetails);
        $this->assertFalse($first->periodicalIssue->borrowable);
        $this->assertSame(7, $second->periodicalIssue->loan_days);
        $this->assertSame(2, BookDetail::publicCatalog()->where('book_data_id', $title->id)->count());
    }

    public function test_deleting_one_issue_preserves_other_issues_and_records(): void
    {
        $title = BookData::create(['book_title' => 'Test Journal', 'language_id' => Language::query()->value('id')]);
        $attributes = ['book_data_id' => $title->id, 'catalog_kind' => 'journal', 'format' => 'Journal', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => Publisher::query()->value('id')];
        $first = BookDetail::create($attributes);
        $second = BookDetail::create($attributes);
        $first->periodicalIssue()->create(['issue_number' => '1']);
        $second->periodicalIssue()->create(['issue_number' => '2']);
        $condition = BookCondition::query()->value('id');
        $copy1 = Book::create(['book_detail_id' => $first->id, 'book_condition_id' => $condition, 'accession_number' => 'ISSUE-1', 'status' => 'available']);
        $copy2 = Book::create(['book_detail_id' => $second->id, 'book_condition_id' => $condition, 'accession_number' => 'ISSUE-2', 'status' => 'available']);

        app(CatalogDeletionService::class)->delete(auth()->user(), 'issue', [$first->id], false);
        $this->assertTrue($first->fresh()->trashed());
        $this->assertTrue($copy1->fresh()->trashed());
        $this->assertNotNull(BookDetail::find($second->id));
        $this->assertNotNull(Book::find($copy2->id));
        $this->assertNotNull($title->fresh());
        $this->assertDatabaseHas('periodical_issues', ['book_detail_id' => $first->id]);
    }

    public function test_marc_import_creates_issues_under_one_title(): void
    {
        $service = app(ExtractMarcData::class);
        $result = $service->importRecords(auth()->user(), [
            ['title' => 'MARC Journal', 'catalog_kind' => 'journal', 'issn' => '1234-5678', 'issue_label' => 'Issue 1'],
            ['title' => 'MARC Journal', 'catalog_kind' => 'journal', 'issn' => '1234-5678', 'issue_label' => 'Issue 2'],
        ], ['accession_prefix' => 'MARCTEST-', 'start_accession_number' => 1]);
        $this->assertSame(2, $result['imported_count']);
        $title = BookData::where('book_title', 'MARC Journal')->firstOrFail();
        $this->assertSame(2, $title->bookDetails()->where('catalog_kind', 'journal')->count());
        $this->assertDatabaseHas('periodical_issues', ['issue_label' => 'Issue 1']);
        $this->assertDatabaseHas('periodical_issues', ['issue_label' => 'Issue 2']);
    }

    public function test_add_form_shows_fields_for_the_selected_catalog_type(): void
    {
        $form = Livewire::test(AddBookForm::class);
        $form->assertSee('Book Title')->assertSee('Auto-Fill');
        $form->set('catalogKind', 'journal')->assertSee('Journal Title')->assertSee('Issue number')
            ->assertSee('Publisher')->assertSee('Save Journal')->assertDontSee('Asset metadata')->assertDontSee('Auto-Fill');
        $form->set('catalogKind', 'magazine')->assertSee('Magazine Title')->assertSee('Save Magazine');
        $form->set('catalogKind', 'equipment')->assertSee('Item Name')->assertSee('Asset metadata')
            ->assertSee('Save Physical Item')->assertDontSee('Issue number');
    }

    public function test_catalog_form_saves_each_item_type_and_issue_details(): void
    {
        foreach (['book', 'equipment', 'magazine', 'journal'] as $kind) {
            $form = Livewire::test(AddBookForm::class)
                ->set('catalogKind', $kind)
                ->set('bookTitle', 'Test '.$kind)
                ->set('accessionNumber', 'TEST-'.$kind)
                ->set('callNumber', 'TEST')
                ->set('newAuthorFirstName', 'Test')
                ->set('newAuthorLastName', 'Author');
            if (in_array($kind, ['magazine', 'journal'], true)) {
                $form->set('issueNumber', '12')->set('issueBorrowable', false)->set('issueLoanDays', 7);
            }
            $form->call('submit')->assertHasNoErrors()->assertSet('showFeedback', true);
            $detail = BookDetail::where('catalog_kind', $kind)->whereHas('bookData', fn ($q) => $q->where('book_title', 'Test '.$kind))->firstOrFail();
            $this->assertDatabaseHas('books', ['book_detail_id' => $detail->id, 'accession_number' => 'TEST-'.$kind]);
            if (in_array($kind, ['magazine', 'journal'], true)) {
                $this->assertDatabaseHas('periodical_issues', ['book_detail_id' => $detail->id, 'issue_number' => '12', 'borrowable' => false, 'loan_days' => 7]);
            }
        }
    }

    public function test_submit_shows_validation_modal_and_preserves_entered_values(): void
    {
        Livewire::test(AddBookForm::class)
            ->set('bookTitle', 'Unfinished title')
            ->call('submit')
            ->assertSet('showFeedback', true)
            ->assertSet('bookTitle', 'Unfinished title')
            ->assertHasErrors(['accessionNumber', 'callNumber'])
            ->assertSee('Unable to save');
    }

    public function test_book_cannot_be_saved_without_an_author(): void
    {
        Livewire::test(AddBookForm::class)
            ->set('bookTitle', 'Missing author')->set('accessionNumber', 'NO-AUTHOR')->set('callNumber', 'TEST')
            ->call('save')->assertHasErrors(['authorSearch']);
        $this->assertDatabaseMissing('books', ['accession_number' => 'NO-AUTHOR']);
    }

    public function test_periodical_requires_issue_identifier_and_valid_issn_format(): void
    {
        $form = Livewire::test(AddBookForm::class)
            ->set('catalogKind', 'journal')->set('bookTitle', 'Test journal')
            ->set('accessionNumber', 'VALIDATION-1')->set('issn', 'invalid');
        $form->call('save')->assertHasErrors(['issn', 'issueNumber']);
        $form->set('issn', '1234-567X')->set('issueLabel', 'Spring 2026')
            ->call('submit')->assertHasNoErrors()->assertSet('showFeedback', true);
    }

    public function test_switching_item_type_does_not_save_or_validate_inapplicable_fields(): void
    {
        Livewire::test(AddBookForm::class)
            ->set('catalogKind', 'journal')->set('issueDate', 'not-a-date')
            ->set('catalogKind', 'equipment')->set('bookTitle', 'Microscope')
            ->set('accessionNumber', 'TYPE-SWITCH')->set('issueDate', 'not-a-date')
            ->set('isbn', 'unrelated')->set('authorSearch', 'Unrelated author')
            ->set('manufacturer', 'Example maker')->call('submit')->assertHasNoErrors()
            ->assertSet('showFeedback', true);

        $detail = BookDetail::where('catalog_kind', 'equipment')->whereHas('bookData', fn ($q) => $q->where('book_title', 'Microscope'))->firstOrFail();
        $this->assertNull($detail->isbn);
        $this->assertSame('Example maker', $detail->manufacturer);
        $this->assertCount(0, $detail->bookData->authors);
        $this->assertNull($detail->periodicalIssue);
    }

    public function test_existing_issue_is_rejected_with_copy_guidance(): void
    {
        $title = BookData::create(['book_title' => 'Existing journal', 'language_id' => Language::query()->value('id')]);
        $detail = BookDetail::create(['book_data_id' => $title->id, 'catalog_kind' => 'journal', 'format' => 'Journal', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => Publisher::query()->value('id')]);
        $detail->periodicalIssue()->create(['issue_number' => '2']);
        Livewire::test(AddBookForm::class)
            ->set('catalogKind', 'journal')->set('periodicalTitleId', $title->id)
            ->set('accessionNumber', 'DUPLICATE-ISSUE')->set('issueNumber', '2')
            ->call('submit')->assertHasErrors(['issueNumber'])->assertSee('Add another copy');
        $this->assertDatabaseMissing('books', ['accession_number' => 'DUPLICATE-ISSUE']);
    }

    public function test_physical_item_does_not_receive_book_metadata_defaults(): void
    {
        Livewire::test(AddBookForm::class)
            ->set('catalogKind', 'equipment')->set('bookTitle', 'Calculator')
            ->set('accessionNumber', 'EQUIPMENT-1')->call('submit')->assertHasNoErrors()->assertSet('showFeedback', true);
        $detail = BookDetail::where('catalog_kind', 'equipment')->whereHas('bookData', fn ($q) => $q->where('book_title', 'Calculator'))->firstOrFail();
        $this->assertSame('Equipment', $detail->format);
        $this->assertSame('Unknown', $detail->publisher->name);
        $this->assertSame('Unknown', $detail->bookData->language->lang);
    }

    public function test_selecting_existing_periodical_preserves_title_metadata_and_publisher(): void
    {
        $title = BookData::create(['book_title' => 'Existing journal', 'subtitle' => 'Original subtitle', 'language_id' => Language::query()->value('id')]);
        $publisher = Publisher::firstOrCreate(['name' => 'Journal publisher']);
        BookDetail::create(['book_data_id' => $title->id, 'catalog_kind' => 'journal', 'format' => 'Journal', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => $publisher->id]);
        Livewire::test(AddBookForm::class)
            ->set('catalogKind', 'journal')->set('periodicalTitleId', $title->id)
            ->assertSet('publisherId', $publisher->id)->assertDontSee('Subtitle')
            ->set('accessionNumber', 'EXISTING-ISSUE')->set('issueLabel', 'Spring')
            ->call('submit')->assertHasNoErrors()->assertSet('showFeedback', true);
        $this->assertSame('Original subtitle', $title->fresh()->subtitle);
        $this->assertDatabaseHas('book_details', ['book_data_id' => $title->id, 'publisher_id' => $publisher->id]);
    }

    public function test_catalog_filters_separate_issues_and_physical_items(): void
    {
        foreach (['book', 'equipment', 'magazine', 'journal'] as $kind) {
            $title = BookData::create(['book_title' => 'Filter '.$kind, 'language_id' => Language::query()->value('id')]);
            $detail = BookDetail::create(['book_data_id' => $title->id, 'catalog_kind' => $kind, 'format' => 'Book', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => Publisher::query()->value('id')]);
            Book::create(['book_detail_id' => $detail->id, 'book_condition_id' => BookCondition::query()->value('id'), 'accession_number' => 'FILTER-'.$kind, 'status' => 'available']);
        }
        $manager = new class extends BookManager
        {
            public function accessions(): array
            {
                return collect((new CatalogListQuery(auth()->user(), $this->only(['inventoryView', 'catalogFilter']) + ['perPage' => 100]))->data()['books']->items())->pluck('accession_number')->filter(fn ($value) => str_starts_with($value, 'FILTER-'))->sort()->values()->all();
            }
        };
        $manager->inventoryView = 'Copies';
        $this->assertCount(4, $manager->accessions());
        foreach (['books' => 'book', 'physical' => 'equipment', 'magazine' => 'magazine', 'journal' => 'journal'] as $filter => $kind) {
            $manager->catalogFilter = $filter;
            $this->assertSame(['FILTER-'.$kind], $manager->accessions());
        }
    }

    public function test_catalog_detail_modal_displays_fields_for_each_type(): void
    {
        $title = BookData::create(['book_title' => 'Example item', 'language_id' => Language::query()->value('id')]);
        $attributes = ['book_data_id' => $title->id, 'format' => 'Book', 'call_number' => 'TEST', 'book_type_id' => BookType::query()->value('id'), 'publisher_id' => Publisher::query()->value('id')];
        $journal = BookDetail::create($attributes + ['catalog_kind' => 'journal', 'issn' => '1234-5678']);
        $journal->periodicalIssue()->create(['volume' => '8', 'issue_number' => '2', 'borrowable' => false]);
        Livewire::test(\App\Livewire\Pages\Dashboard\BookDetail::class)->call('loadBookDetail', $journal->id)
            ->assertSee('Journal')->assertSee('1234-5678')->assertSee('Issue Number')->assertSee('Library use only')->assertDontSee('Manufacturer / Brand');
        $item = BookDetail::create($attributes + ['catalog_kind' => 'equipment', 'manufacturer' => 'Example Maker']);
        Livewire::test(\App\Livewire\Pages\Dashboard\BookDetail::class)->call('loadBookDetail', $item->id)
            ->assertSee('Physical Item')->assertSee('Example Maker')->assertSee('Package Contents')->assertDontSee('Issue Number');
    }
}
