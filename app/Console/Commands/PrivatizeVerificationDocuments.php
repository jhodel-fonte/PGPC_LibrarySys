<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\VerificationDocuments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PrivatizeVerificationDocuments extends Command
{
    protected $signature = 'verifications:privatize {--apply : Copy and verify private files, then remove public copies}';
    protected $description = 'Preview or migrate existing verification documents to private storage';

    public function handle(VerificationDocuments $documents): int
    {
        $failed = 0;
        $apply = $this->option('apply');
        $this->info($apply ? 'Applying verified private copies.' : 'Preview only. Use --apply after backing up documents.');
        Student::withTrashed()->whereNotNull('verification_document_path')->orderBy('id')->chunkById(100, function ($students) use ($documents, $apply, &$failed) {
            foreach ($students as $student) {
                $path = $student->verification_document_path;
                if (! $documents->safePath($path)) {
                    $this->warn('Student '.$student->id.': nonstandard path requires manual review.');
                    $failed++;
                    continue;
                }
                $public = Storage::disk('public');
                $private = Storage::disk('local');
                if (! $public->exists($path)) {
                    if (! $private->exists($path)) { $failed++; $this->warn('Student '.$student->id.': document missing.'); }
                    continue;
                }
                if (! $apply) { $this->line('Student '.$student->id.': public document needs migration.'); continue; }
                try {
                    $content = $public->get($path);
                    if ($private->exists($path) && ! hash_equals(hash('sha256', $content), hash('sha256', $private->get($path)))) {
                        throw new \RuntimeException('Private destination differs; refusing to overwrite.');
                    }
                    if (! $private->exists($path) && ! $private->put($path, $content)) throw new \RuntimeException('Private copy failed.');
                    if (! hash_equals(hash('sha256', $content), hash('sha256', $private->get($path)))) throw new \RuntimeException('Private copy verification failed.');
                    if ($student->fresh()?->verification_document_path === $path && ! $public->delete($path)) throw new \RuntimeException('Could not remove public copy.');
                } catch (\Throwable $e) {
                    $failed++;
                    $this->warn('Student '.$student->id.': '.$e->getMessage());
                }
            }
        });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
