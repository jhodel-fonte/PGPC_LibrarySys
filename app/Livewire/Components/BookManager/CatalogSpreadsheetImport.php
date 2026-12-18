<?php

namespace App\Livewire\Components\BookManager;

use App\Models\CatalogImport;
use App\Queries\CatalogImportQuery;
use App\Services\CatalogImportActions;
use App\Services\CatalogSpreadsheetImportService;
use App\Services\EmployeeRoleService;
use App\Services\ExtractMarcData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CatalogSpreadsheetImport extends Component
{
    use WithFileUploads, WithPagination;

    // Upload state
    public $spreadsheet;

    public string $selectedFileName = '';

    public string $selectedFileSize = '';

    public string $detectedFileType = ''; // 'spreadsheet' or 'marc'

    public bool $hasSelectedFile = false;

    public ?string $fileValidationError = null;

    // Cataloging options
    public string $defaultCollection = 'General Circulation';

    public string $defaultMaterialType = 'Book';

    public bool $autoGenerateAccession = true;

    public string $accessionPrefix = 'PGPC-2026-';

    public int $startAccessionNumber = 1001;

    // Review / Processed state
    public ?int $catalogImportId = null;

    public ?string $marcImportKey = null;

    public array $marcFileSummary = [];

    // Notifications & Status
    public ?string $message = null;

    public ?string $messageType = null;

    public bool $importCompleted = false;

    public int $importedCount = 0;

    public int $failedCount = 0;

    // Spreadsheet Preview & Table state
    public string $activeTab = 'all'; // 'all', 'ready', 'issues'

    public string $search = '';

    public int $perPage = 10;

    public ?int $inspectRowId = null;

    public ?array $inspectRowData = null;

    protected const MARC_EXTENSIONS = ['mrc', 'marc', 'dat', 'xml'];

    protected const SPREADSHEET_EXTENSIONS = ['xlsx', 'xls', 'csv', 'txt'];

    protected const ALL_ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'csv', 'txt', 'mrc', 'marc', 'dat', 'xml'];

    public function mount(): void
    {
        $this->accessionPrefix = 'PGPC-'.now('Asia/Manila')->year.'-';
        $data = app(CatalogImportActions::class)->initial(auth()->user());
        $this->startAccessionNumber = $data['accession'] && preg_match('/(\d+)$/', $data['accession'], $matches) ? ((int) $matches[1]) + 1 : 1001;
        $this->catalogImportId = $data['import']?->id;
    }

    /**
     * Triggered when file input updates.
     */
    public function updatedSpreadsheet(): void
    {
        $this->fileValidationError = null;
        $this->message = null;
        $this->messageType = null;

        if (! $this->spreadsheet) {
            $this->hasSelectedFile = false;

            return;
        }

        try {
            $this->validate([
                'spreadsheet' => 'required|file|max:51200', // 50MB
            ]);

            $ext = strtolower($this->spreadsheet->getClientOriginalExtension());

            if (! in_array($ext, self::ALL_ALLOWED_EXTENSIONS, true)) {
                $this->fileValidationError = "Unsupported file format (.{$ext}). Please select an Excel (.xlsx, .xls), CSV (.csv, .txt), or MARC (.mrc, .marc, .dat, .xml) file.";
                $this->clearFile();

                return;
            }

            $this->selectedFileName = $this->spreadsheet->getClientOriginalName();
            $this->selectedFileSize = $this->formatBytes($this->spreadsheet->getSize());
            $this->detectedFileType = $this->isMarcFile($ext) ? 'marc' : 'spreadsheet';
            $this->hasSelectedFile = true;
        } catch (Throwable $e) {
            $this->fileValidationError = 'File upload failed: '.$e->getMessage();
            $this->clearFile();
        }
    }

    /**
     * Clear selected file before review.
     */
    public function clearFile(): void
    {
        $this->reset('spreadsheet', 'selectedFileName', 'selectedFileSize', 'detectedFileType', 'hasSelectedFile');
    }

    /**
     * Step 1 -> Step 2: Process and validate file records for preview.
     */
    public function review(CatalogSpreadsheetImportService $service): void
    {
        @set_time_limit(300);
        $this->resetValidation('spreadsheet');
        $this->fileValidationError = null;
        $this->message = null;
        $this->messageType = null;

        if (! $this->spreadsheet) {
            $this->fileValidationError = 'Please select a catalog file to review.';

            return;
        }

        $extension = strtolower($this->spreadsheet->getClientOriginalExtension());

        // Handle MARC file review
        if ($this->isMarcFile($extension)) {
            try {
                $this->reviewMarcFile($extension);
            } catch (Throwable $exception) {
                Log::error('MARC review failed.', ['exception' => $exception]);
                $this->fileValidationError = 'Could not read the MARC file. Check the file format and try again.';
            }

            return;
        }

        // Handle Spreadsheet review
        $originalName = $this->spreadsheet->getClientOriginalName();
        try {
            $import = $service->review(auth()->user(), $this->spreadsheet, [
                'default_material_type' => $this->defaultMaterialType, 'default_collection' => $this->defaultCollection,
                'auto_generate_accession' => $this->autoGenerateAccession, 'accession_prefix' => $this->accessionPrefix,
                'start_accession_number' => $this->startAccessionNumber,
            ]);
            $this->catalogImportId = $import->id;

            $validCount = $import->summary['valid_count'] ?? 0;
            $invalidCount = $import->summary['invalid_count'] ?? 0;

            $this->message = "{$import->total_rows} row(s) read from {$originalName}. {$validCount} ready to import".($invalidCount > 0 ? ", {$invalidCount} with issues." : '.');
            $this->messageType = $invalidCount > 0 ? 'warning' : 'info';

            $this->reset('spreadsheet', 'hasSelectedFile');
            $this->resetPage();
        } catch (Throwable $exception) {
            Log::error('Catalog spreadsheet review failed.', [
                'file_name' => $originalName,
                'user_id' => auth()->id(),
                'exception' => $exception,
            ]);

            $this->catalogImportId = null;
            $this->fileValidationError = 'Could not process the spreadsheet. Check its format and try again.';
            $this->message = $this->fileValidationError;
            $this->messageType = 'error';
            $this->reset('spreadsheet', 'hasSelectedFile');
        }
    }

    /**
     * Process MARC format upload.
     */
    protected function reviewMarcFile(string $extension): void
    {
        Storage::disk('local')->makeDirectory('marc_uploads');
        $name = $this->spreadsheet->getClientOriginalName();
        $safeName = 'marc_'.time().'_'.Str::random(10).'.'.$extension;
        $storedPath = $this->spreadsheet->storeAs('marc_uploads', $safeName, 'local');
        $this->marcImportKey = 'marc_'.(auth()->id() ?? 'guest').'_'.Str::random(16);

        $result = app(ExtractMarcData::class)->extractFromFile(
            Storage::disk('local')->path($storedPath),
            $name,
            $this->marcImportKey
        );

        $this->reset('spreadsheet', 'hasSelectedFile');

        if (! $result['success'] || empty($result['records'])) {
            $this->marcImportKey = null;
            $this->message = $result['error'] ?? 'No valid MARC records were found in the selected file.';
            $this->messageType = 'warning';

            return;
        }

        $this->marcFileSummary = $result['summary'];
        $this->message = null;
        $this->messageType = null;
    }

    /**
     * Check if extension or contents correspond to a MARC file.
     */
    protected function isMarcFile(string $extension): bool
    {
        if (in_array($extension, self::MARC_EXTENSIONS, true)) {
            return true;
        }

        if ($extension === 'txt' && $this->spreadsheet) {
            $handle = @fopen($this->spreadsheet->getRealPath(), 'rb');
            $head = $handle ? (string) fread($handle, 5) : '';
            if ($handle) {
                fclose($handle);
            }

            return (bool) preg_match('/^\d{5}$/', $head);
        }

        return false;
    }

    /**
     * Step 2 -> Step 3: Dispatch background queue job to commit valid rows into library catalog.
     */
    #[On('marc-import-ready')]
    public function startMarcImport(int $importId): void
    {
        $import = app(CatalogImportActions::class)->find(auth()->user(), $importId, 'marc');
        $this->catalogImportId = $import->id;
        $this->marcImportKey = null;
        unset($this->catalogImport);
        $this->importSpreadsheet();
    }

    public function importSpreadsheet(): void
    {
        $import = $this->catalogImport;
        if (! $import) {
            return;
        }

        try {
            $result = app(CatalogImportActions::class)->start(auth()->user(), $import->id, route(EmployeeRoleService::getRoutePrefix().'book-management.index'));
        } catch (Throwable $exception) {
            report($exception);
            $this->message = 'Could not start the import. Check the queue configuration and try again.';
            $this->messageType = 'error';

            return;
        }
        if ($result !== 'queued') {
            $this->message = $result === 'empty' ? 'There are no valid rows left to import. Review the issues or upload a revised file.' : 'This import is already running or has completed.';
            $this->messageType = 'warning';

            return;
        }
        unset($this->catalogImport);

        $this->message = 'Import is running in the background. You can safely refresh, browse other pages, or close this tab.';
        $this->messageType = 'info';

        $this->dispatch('show-toast', [
            'type' => 'info',
            'title' => 'Import Queued in Background',
            'message' => 'Adding records to the database. You can safely refresh or navigate away.',
        ]);
    }

    public function cancelImport(): void
    {
        $import = $this->catalogImport;
        if (! $import) {
            return;
        }

        $cancelled = app(CatalogImportActions::class)->cancel(auth()->user(), $import->id);

        unset($this->catalogImport);
        $this->message = $cancelled
            ? 'Import cancelled. Records already imported were kept; remaining rows were not imported.'
            : 'This import has already finished or stopped.';
        $this->messageType = $cancelled ? 'warning' : 'info';
    }

    /**
     * Open inspect details modal for a single spreadsheet row.
     */
    public function inspectRow(int $rowId): void
    {
        $row = app(CatalogImportActions::class)->row(auth()->user(), $rowId);
        if ($row) {
            $rawData = is_array($row->raw_data) ? $row->raw_data : (json_decode($row->raw_data ?? '{}', true) ?: []);
            $errors = is_array($row->errors) ? $row->errors : (json_decode($row->errors ?? '[]', true) ?: []);

            $this->inspectRowId = $row->id;
            $this->inspectRowData = [
                'id' => $row->id,
                'row_number' => $row->row_number,
                'status' => $row->status,
                'raw_data' => $rawData,
                'errors' => $errors,
            ];
        }
    }

    /**
     * Close inspect details modal.
     */
    public function closeInspectModal(): void
    {
        $this->inspectRowId = null;
        $this->inspectRowData = null;
    }

    /**
     * Reset import back to initial upload state.
     */
    public function resetImport(): void
    {
        if ($this->catalogImport?->status === 'importing') {
            $this->message = 'The import is still running. Wait for it to finish before starting over.';
            $this->messageType = 'warning';

            return;
        }
        if ($this->catalogImport) {
            app(CatalogImportActions::class)->cleanupSource(auth()->user(), $this->catalogImport->id);
        }

        $this->reset(
            'spreadsheet',
            'selectedFileName',
            'selectedFileSize',
            'detectedFileType',
            'hasSelectedFile',
            'fileValidationError',
            'catalogImportId',
            'marcImportKey',
            'marcFileSummary',
            'message',
            'messageType',
            'activeTab',
            'search',
            'inspectRowId',
            'inspectRowData',
            'importCompleted',
            'importedCount',
            'failedCount'
        );

        $this->resetPage();
    }

    /**
     * Generate and download sample CSV template for librarians.
     */
    public function downloadTemplate(): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="pgpc_catalog_import_template.csv"',
        ];

        $columns = [
            'title',
            'author',
            'accession_no',
            'material_type',
            'isbn',
            'call_number',
            'publisher',
            'publisher_address',
            'publication_year',
            'categories',
            'subject',
            'sublocation',
        ];

        $sampleRows = [
            [
                'Introduction to Modern Database Systems',
                'C. J. Date; Hugh Darwen',
                'PGPC-2026-0001',
                'Book',
                '978-0321197849',
                'QA76.9.D3 D37',
                'Addison-Wesley',
                'Boston, MA',
                '2022',
                'Computer Science; Information Technology',
                'Database Management; Relational Databases',
                'General Circulation',
            ],
            [
                'Philippine History and Government',
                'Gregorio F. Zaide; Sonia M. Zaide',
                'PGPC-2026-0002',
                'Book',
                '978-9710860579',
                'DS668 .Z35',
                'All-Nations Publishing',
                'Quezon City, Philippines',
                '2021',
                'History; Social Sciences',
                'Philippine Politics; Philippine Republic',
                'Filipiniana Section',
            ],
            [
                'Research Design: Qualitative and Quantitative Approaches',
                'John W. Creswell; J. David Creswell',
                '',
                'Book',
                '978-1506386706',
                'H62 .C69 2018',
                'SAGE Publications',
                'Thousand Oaks, CA',
                '2018',
                'Social Sciences; Research Methods',
                'Qualitative Research; Mixed Methods',
                'Reference Section',
            ],
        ];

        $callback = function () use ($columns, $sampleRows) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
            fputcsv($file, $columns);
            foreach ($sampleRows as $row) {
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function getCatalogImportProperty(): ?CatalogImport
    {
        return app(CatalogImportActions::class)->find(auth()->user(), $this->catalogImportId);
    }

    protected function formatBytes(int $bytes, int $precision = 1): string
    {
        if ($bytes <= 0) {
            return '0 KB';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;

        return round($bytes / pow(1024, $power), $precision).' '.$units[$power];
    }

    private function effectiveUploadLimit(): int
    {
        $limits = [50 * 1024 * 1024];
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $value = ini_get($setting);
            $bytes = $value !== false && $value !== '' ? ini_parse_quantity($value) : 0;
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return min($limits);
    }

    public function render()
    {
        $catalogImport = $this->catalogImport;
        $paginatedRows = null;
        $validRows = 0;
        $importedRows = 0;
        $issueRows = 0;
        $totalRows = 0;
        $isImporting = false;
        $progressPercent = 0;

        if ($catalogImport) {
            $isImporting = $catalogImport->status === 'importing';

            // Auto-detect background completion or failure
            if ($catalogImport->status === 'completed' && ! $this->importCompleted) {
                $this->importCompleted = true;
                $this->importedCount = (int) $catalogImport->imported_rows;
                $this->failedCount = (int) $catalogImport->failed_rows;
                $this->message = "Import completed! Successfully imported {$catalogImport->imported_rows} record(s) into the library catalog.".($catalogImport->failed_rows > 0 ? " ({$catalogImport->failed_rows} had issues)." : '');
                $this->messageType = $catalogImport->failed_rows > 0 ? 'warning' : 'success';
                $this->activeTab = $this->importedCount > 0 ? 'imported' : 'issues';
            } elseif ($catalogImport->status === 'failed' && $this->messageType !== 'error') {
                $this->message = $catalogImport->summary['error'] ?? 'The import stopped unexpectedly. Review the issues below and try again.';
                $this->messageType = 'error';
            } elseif ($catalogImport->status === 'cancelled' && $this->messageType !== 'warning') {
                $this->message = 'Import cancelled. Records already imported were kept; remaining rows were not imported.';
                $this->messageType = 'warning';
            }

            extract(app(CatalogImportQuery::class)->page(auth()->user(), $catalogImport->id, $this->activeTab, $this->search, $this->perPage));

        }

        $routePrefix = EmployeeRoleService::getRoutePrefix();

        return view('livewire.components.book-manager.catalog-spreadsheet-import', [
            'catalogImport' => $catalogImport,
            'paginatedRows' => $paginatedRows,
            'totalRows' => $totalRows,
            'validRows' => $validRows,
            'importedRows' => $importedRows,
            'issueRows' => $issueRows,
            'isImporting' => $isImporting,
            'progressPercent' => $progressPercent,
            'routePrefix' => $routePrefix,
            'uploadLimitBytes' => $this->effectiveUploadLimit(),
            'uploadLimitLabel' => $this->formatBytes($this->effectiveUploadLimit()),
        ]);
    }
}
