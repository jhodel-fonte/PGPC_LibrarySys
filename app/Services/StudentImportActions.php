<?php

namespace App\Services;

use App\Jobs\ProcessStudentImport;
use App\Jobs\SendStudentImportInvitation;
use App\Models\Account;
use App\Models\StudentImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class StudentImportActions
{
    private function authorize(Account $actor): void
    {
        abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canCreateStudent($actor), 403);
    }

    public function latest(Account $actor): ?StudentImport
    {
        $this->authorize($actor);

        return StudentImport::where('uploaded_by', $actor->id)->latest('id')->first();
    }

    public function find(Account $actor, int $id): StudentImport
    {
        $this->authorize($actor);

        return StudentImport::where('uploaded_by', $actor->id)->findOrFail($id);
    }

    public function inspect(Account $actor, UploadedFile $file): StudentImport
    {
        return AuditTrail::forActor($actor, function () use ($actor, $file) {
            $this->authorize($actor);
            Validator::make(['spreadsheet' => $file], ['spreadsheet' => 'required|file|max:51200|extensions:csv,xlsx,xls'])->validate();
            abort_if(StudentImport::where('uploaded_by', $actor->id)->where('status', 'importing')->exists(), 409, 'An import is already running.');
            $path = $file->store('student-imports', 'local');
            try {
                return AuditTrail::transaction('Student import inspected', function () use ($actor, $file, $path) {
                    $import = StudentImport::create(['uploaded_by' => $actor->id, 'filename' => $file->getClientOriginalName(), 'file_path' => $path]);
                    app(StudentSpreadsheetImportService::class)->inspect($import);

                    return $import->fresh();
                });
            } catch (\Throwable $exception) {
                Storage::disk('local')->delete($path);
                throw $exception;
            }
        }, 'student_import.inspect');
    }

    public function review(Account $actor, int $id, array $mapping): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Student import reviewed', function () use ($actor, $id, $mapping) {
            $import = $this->find($actor, $id);
            $import = StudentImport::lockForUpdate()->findOrFail($import->id);
            if (! in_array($import->status, ['reviewing', 'reviewed'], true)) {
                return;
            }
            Validator::make(['mapping' => $mapping], ['mapping' => 'array|max:100'])->validate();
            abort_if(array_diff(array_keys($mapping), array_keys($import->headers)), 422);
            app(StudentSpreadsheetImportService::class)->stage($import, $mapping);
        }), 'student_import.review');
    }

    private function requireAtomicQueue(): void
    {
        if (DB::connection(config('queue.connections.database.connection'))->getName() !== DB::connection()->getName()) {
            throw new \LogicException('Imports and continuation jobs must share a database connection.');
        }
    }

    public function start(Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Student import started', function () use ($actor, $id) {
            $this->find($actor, $id);
            $this->requireAtomicQueue();
            $import = StudentImport::lockForUpdate()->findOrFail($id);
            if ($import->status !== 'reviewed' || ! $import->rows()->where('status', 'pending')->exists()) {
                return;
            }
            $import->update(['status' => 'importing']);
            ProcessStudentImport::dispatch($id)->onConnection('database')->beforeCommit();
        }), 'student_import.start');
    }

    public function cancel(Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Student import cancelled', function () use ($actor, $id) {
            $this->find($actor, $id);
            $import = StudentImport::lockForUpdate()->findOrFail($id);
            if (in_array($import->status, ['reviewed', 'importing'], true)) {
                $import->update(['status' => 'cancelled']);
            }
        }), 'student_import.cancel');
    }

    public function retryInvitation(Account $actor, int $id, int $rowId): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Student invitation retried', function () use ($actor, $id, $rowId) {
            $this->find($actor, $id);
            $this->requireAtomicQueue();
            $import = StudentImport::lockForUpdate()->findOrFail($id);
            $row = $import->rows()->whereKey($rowId)->where('email_status', 'failed')->lockForUpdate()->firstOrFail();
            if (! $row->account_id) {
                return;
            }
            $row->update(['email_status' => 'pending', 'email_error' => null]);
            SendStudentImportInvitation::dispatch($row->id)->onConnection('database')->beforeCommit();
        }), 'student_import.retry_invitation');
    }

    public function data(Account $actor, ?int $id): array
    {
        $this->authorize($actor);
        $import = $id ? $this->find($actor, $id) : null;
        $rows = $import ? $import->rows()->orderBy('id')->limit(25)->get() : collect();

        return ['import' => $import, 'rows' => $rows,
            'counts' => $import ? $import->rows()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status') : collect(),
            'emailCounts' => $import ? $import->rows()->whereNotNull('email_status')->selectRaw('email_status, COUNT(*) as total')->groupBy('email_status')->pluck('total', 'email_status') : collect(),
            'failedEmails' => $import ? $import->rows()->where('email_status', 'failed')->orderBy('id')->limit(25)->get() : collect()];
    }

    public function writeErrors(Account $actor, int $id, $stream): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $id, $stream) {
            $import = $this->find($actor, $id);
            fputcsv($stream, ['Row', 'Student ID', 'Email', 'Error'], ',', '"', '');
            foreach ($import->rows()->whereIn('status', ['invalid', 'failed'])->orderBy('id')->lazyById(100) as $row) {
                $safe = fn ($value) => preg_match('/^[=+@\-\t\r]/', (string) $value) ? "'".$value : $value;
                fputcsv($stream, [$row->row_number, $safe($row->data['school_id_number'] ?? ''), $safe($row->data['email'] ?? ''), $safe($row->error)], ',', '"', '');
            }
        });
    }
}
