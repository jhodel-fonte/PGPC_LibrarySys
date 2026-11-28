<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SpreadsheetExport
{
    public const MAX_ROWS = 50000;
    private static array $cacheDirectories = [];

    public static function release(Spreadsheet $spreadsheet): void
    {
        $spreadsheet->disconnectWorksheets();
        $id = spl_object_id($spreadsheet);
        if (isset(self::$cacheDirectories[$id])) {
            \Illuminate\Support\Facades\File::deleteDirectory(self::$cacheDirectories[$id]);
            unset(self::$cacheDirectories[$id]);
        }
    }

    public static function download(string $filename, array $sheets)
    {
        $spreadsheet = self::workbook($sheets);
        return response()->streamDownload(function () use ($spreadsheet) {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                self::release($spreadsheet);
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public static function workbook(array $sheets): Spreadsheet
    {
        $directory = storage_path('framework/cache/exports/'.\Illuminate\Support\Str::uuid());
        $previousCache = \PhpOffice\PhpSpreadsheet\Settings::getCache();
        $cache = new \Illuminate\Cache\Repository(new \Illuminate\Cache\FileStore(
            app('files'), $directory, null, [\PhpOffice\PhpSpreadsheet\Cell\Cell::class, \PhpOffice\PhpSpreadsheet\Cell\IgnoredErrors::class]
        ));
        \PhpOffice\PhpSpreadsheet\Settings::setCache($cache);
        $spreadsheet = new Spreadsheet();
        self::$cacheDirectories[spl_object_id($spreadsheet)] = $directory;
        try {
            $totalRows = 0;
            foreach ($sheets as $name => $rows) {
                $sheet = $spreadsheet->getSheetCount() === 1 && $spreadsheet->getActiveSheet()->getTitle() === 'Worksheet'
                    ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
                $sheet->setTitle($name);
                $rowIndex = 0;
                foreach ($rows as $row) {
                    // PhpSpreadsheet retains a coordinate index even with disk-cached cells.
                    if (++$totalRows > self::MAX_ROWS) throw new \DomainException('Export exceeds 50,000 rows. Narrow the filters and export again.');
                    foreach (array_values($row) as $column => $value) {
                        $cell = $sheet->getCell([$column + 1, $rowIndex + 1]);
                        if (is_int($value) || is_float($value)) {
                            $cell->setValue($value);
                        } else {
                            $cell->setValueExplicit((string) ($value ?? ''), DataType::TYPE_STRING);
                        }
                    }
                    $rowIndex++;
                }
                $sheet->freezePane('A2');
            }
            $spreadsheet->setActiveSheetIndex(0);
            return $spreadsheet;
        } catch (\Throwable $e) {
            self::release($spreadsheet);
            throw $e;
        } finally {
            \PhpOffice\PhpSpreadsheet\Settings::setCache($previousCache);
        }
    }
}
