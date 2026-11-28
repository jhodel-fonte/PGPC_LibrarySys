<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EnrichOpenLibraryTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private int $detailId;
    private int $dataId;

    protected function setUp(): void
    {
        parent::setUp();
        $data = \App\Models\BookData::create(['book_title' => 'Enrichment fixture', 'description' => 'Existing description', 'language_id' => \App\Models\Language::first()->id]);
        $detail = \App\Models\BookDetail::create(['book_data_id' => $data->id, 'isbn' => '978-0140328721', 'pages' => 99,
            'format' => 'Book', 'call_number' => 'ENRICH', 'book_type_id' => \App\Models\BookType::first()->id, 'publisher_id' => \App\Models\Publisher::first()->id]);
        $this->dataId = $data->id;
        $this->detailId = $detail->id;
        Http::fake(['openlibrary.org/api/books*' => Http::response([
            'ISBN:9780140328721' => ['details' => ['description' => 'New description', 'subtitle' => 'A subtitle', 'number_of_pages' => 50, 'publish_date' => '1996'], 'thumbnail_url' => 'https://covers.openlibrary.org/b/id/123-S.jpg'],
        ])]);
    }

    public function test_fills_only_missing_fields_and_dry_run_does_not_save(): void
    {
        $this->artisan('catalog:enrich-openlibrary', ['email' => 'library@example.org', '--after' => $this->detailId - 1, '--dry-run' => true])->assertExitCode(0);
        $this->assertNull(DB::table('book_datas')->where('id', $this->dataId)->value('subtitle'));
        $this->artisan('catalog:enrich-openlibrary', ['email' => 'library@example.org', '--after' => $this->detailId - 1])->assertExitCode(0);
        $this->assertSame('Existing description', DB::table('book_datas')->where('id', $this->dataId)->value('description'));
        $this->assertSame('A subtitle', DB::table('book_datas')->where('id', $this->dataId)->value('subtitle'));
        $this->assertSame(99, DB::table('book_details')->where('id', $this->detailId)->value('pages'));
        $this->assertSame(1996, DB::table('book_details')->where('id', $this->detailId)->value('publication_year'));
        Http::assertSentCount(2);
    }

    public function test_http_failure_stops_without_updating(): void
    {
        Http::swap((new \Illuminate\Http\Client\Factory())->preventStrayRequests());
        Http::fake(['*' => Http::response([], 429)]);
        $this->artisan('catalog:enrich-openlibrary', ['email' => 'library@example.org', '--after' => $this->detailId - 1])->assertExitCode(1);
        $this->assertNull(DB::table('book_datas')->where('id', $this->dataId)->value('subtitle'));
    }
}
