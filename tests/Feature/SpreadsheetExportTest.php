<?php

namespace Tests\Feature;

use App\Services\SpreadsheetExport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SpreadsheetExportTest extends TestCase
{
    public function test_workbook_preserves_text_identifiers_and_does_not_execute_formulas(): void
    {
        $response = SpreadsheetExport::download('report.xlsx', [
            'Students' => [['ID', 'Name'], ['00123', '=1+1']],
            'Empty' => [['Title']],
        ]);
        ob_start();
        $response->sendContent();
        $contents = ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::createReader('Xlsx')->load($path);
            $this->assertSame('00123', $book->getSheetByName('Students')->getCell('A2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $book->getSheetByName('Students')->getCell('B2')->getDataType());
            $this->assertSame('=1+1', $book->getSheetByName('Students')->getCell('B2')->getValue());
            $this->assertSame('Title', $book->getSheetByName('Empty')->getCell('A1')->getValue());
        } finally {
            unlink($path);
        }
    }
    public function test_generator_rows_are_read_once_and_cache_is_removed_after_release(): void
    {
        $count = 0;
        $rows = (function () use (&$count) {
            for ($i = 0; $i < 250; $i++) {
                $count++;
                yield ['00123', 'Row '.$i];
            }
        })();
        $before = glob(storage_path('framework/cache/exports/*')) ?: [];
        $cache = \PhpOffice\PhpSpreadsheet\Settings::getCache();
        $book = SpreadsheetExport::workbook(['Rows' => $rows]);
        $this->assertSame(250, $count);
        $this->assertSame('Row 249', $book->getActiveSheet()->getCell('B250')->getValue());
        $this->assertSame($cache, \PhpOffice\PhpSpreadsheet\Settings::getCache());
        SpreadsheetExport::release($book);
        $this->assertSame($before, glob(storage_path('framework/cache/exports/*')) ?: []);
    }
    public function test_oversized_export_fails_with_filter_guidance_and_cleans_cache(): void
    {
        $before = glob(storage_path('framework/cache/exports/*')) ?: [];
        $rows = (function () {
            for ($i = 0; $i <= SpreadsheetExport::MAX_ROWS; $i++) yield [];
        })();
        try {
            SpreadsheetExport::workbook(['Rows' => $rows]);
            $this->fail('Oversized workbooks must not be published partially.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Narrow the filters', $e->getMessage());
        }
        $this->assertSame($before, glob(storage_path('framework/cache/exports/*')) ?: []);
    }
}
