<?php

namespace App\Jobs;

use App\Models\StudentImport;
use App\Services\StudentImportProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessStudentImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId)
    {
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        app(StudentImportProcessor::class)->process($this->importId);
    }

    public function failed(?Throwable $exception): void
    {
        StudentImport::whereKey($this->importId)->where('status', 'importing')->update(['status' => 'failed', 'error' => 'The import stopped. Previously imported students were kept.']);
    }
}
