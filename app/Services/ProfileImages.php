<?php

namespace App\Services;

use App\Models\Librarian;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class ProfileImages
{
    public function prepare(string $kind, ?UploadedFile $photo): ?string
    {
        if (! $photo) {
            return null;
        }
        if (! in_array($kind, ['student', 'librarian'], true)) {
            throw new \InvalidArgumentException('Invalid profile kind.');
        }
        $configured = config('settings.profile_image_dir.'.$kind, 'image/profile/'.$kind);
        $directory = trim(preg_replace('#^/?storage/#', '', $configured), '/') ?: 'image/profile/'.$kind;
        $path = $photo->store($directory, config('settings.user_images.disk', 'public'));
        if (! $path) {
            throw new \RuntimeException('The photo could not be saved.');
        }

        return $path;
    }

    public function discard(?string $path): void
    {
        if (! $path || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '://')) {
            return;
        }
        try {
            if (! Student::withTrashed()->where('image_url', $path)->exists() && ! Librarian::withTrashed()->where('image_url', $path)->exists()) {
                if (! Storage::disk(config('settings.user_images.disk', 'public'))->delete($path)) {
                    throw new \RuntimeException('Photo cleanup failed.');
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
