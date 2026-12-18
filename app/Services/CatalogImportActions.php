<?php

namespace App\Services;

use App\Jobs\ProcessCatalogImportJob;
use App\Models\Account;
use App\Models\Book;
use App\Models\CatalogImport;
use App\Models\CatalogImportRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class CatalogImportActions
{
    private function authorize(?Account $actor): void
    {
        abort_unless($actor && ! $actor->isDeactivated() && $actor->can('create', Book::class), 403);
    }

    public function find(Account $actor, ?int $id, ?string $source = null): ?CatalogImport
    {
        $this->authorize($actor);

        return $id ? CatalogImport::where('uploaded_by', $actor->id)->when($source, fn ($q) => $q->where('source_type', $source))->findOrFail($id) : null;
    }

    public function initial(Account $actor): array
    {
        $this->authorize($actor);

        return ['accession' => Book::orderByDesc('id')->value('accession_number'),
            'import' => CatalogImport::where('uploaded_by', $actor->id)->where('status', 'importing')->latest('id')->first()];
    }

    public function row(Account $actor, int $id): ?CatalogImportRow
    {
        $this->authorize($actor);

        return CatalogImportRow::whereHas('catalogImport', fn ($q) => $q->where('uploaded_by', $actor->id))->find($id);
    }

    private function requireAtomicQueue(): void
    {
        if (DB::connection(config('queue.connections.database.connection'))->getName() !== DB::connection()->getName()) {
            throw new \LogicException('Catalog import jobs and records must share a database connection.');
        }
    }

    /** queued / empty / stopped; queue failure leaves the previous review state intact. */
    public function start(Account $actor, int $id, string $actionUrl): string
    {
        return AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Catalog import started', function () use ($actor, $id, $actionUrl) {
            $this->find($actor, $id);
            $this->requireAtomicQueue();
            $import = CatalogImport::lockForUpdate()->findOrFail($id);
            if (! $import->rows()->where('status', 'pending')->exists()) {
                return 'empty';
            }
            if (! in_array($import->status, ['reviewing', 'failed'], true)) {
                return 'stopped';
            }
            $import->update(['status' => 'importing']);
            ProcessCatalogImportJob::dispatch($id, $actor->id, $actionUrl)->onConnection('database')->beforeCommit();

            return 'queued';
        }), 'catalog_import.start');
    }

    public function cancel(Account $actor, int $id): bool
    {
        return AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Catalog import cancelled', function () use ($actor, $id) {
            $this->find($actor, $id);
            $import = CatalogImport::lockForUpdate()->findOrFail($id);
            if ($import->status !== 'importing') {
                return false;
            }
            $import->update(['status' => 'cancelled']);

            return true;
        }), 'catalog_import.cancel');
    }

    public function cleanupSource(Account $actor, int $id): void
    {
        $import = $this->find($actor, $id);
        if ($import->status === 'importing') {
            throw new \DomainException('The import is still running.');
        }
        $path = $import->source_file_path;
        if (! is_string($path) || ! preg_match('#^(?:catalog_imports|marc_uploads)/[a-zA-Z0-9_.-]+$#D', $path)) {
            return;
        }
        try {
            Storage::disk('local')->delete($path);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function stageMarc(Account $actor, array $selected, string $filename, array $options): CatalogImport
    {
        return AuditTrail::forActor($actor, function () use ($actor, $selected, $filename, $options) {
            $this->authorize($actor);
            Validator::make(compact('selected', 'filename', 'options'), ['selected' => 'required|array|min:1|max:5000', 'selected.*' => 'array', 'filename' => 'required|string|max:255',
                'options.default_copies' => 'required|integer|min:1|max:100', 'options.duplicate_policy' => 'required|in:skip,update,always_create',
                'options.accession_prefix' => 'nullable|string|max:100', 'options.start_accession_number' => 'required|integer|min:1'])->validate();

            return AuditTrail::transaction('MARC import staged', function () use ($actor, $selected, $filename, $options) {
                $import = CatalogImport::create(['uploaded_by' => $actor->id, 'source_file_name' => $filename, 'source_file_path' => '', 'source_type' => 'marc', 'status' => 'reviewing',
                    'total_rows' => count($selected), 'imported_rows' => 0, 'failed_rows' => 0, 'summary' => ['options' => $options]]);
                foreach ($selected as $index => $record) {
                    $record['author'] = $record['authors'] ?? '';
                    $import->rows()->create(['row_number' => $index + 1, 'raw_data' => $record, 'status' => 'pending']);
                }

                return $import;
            });
        }, 'catalog_import.stage');
    }
}
