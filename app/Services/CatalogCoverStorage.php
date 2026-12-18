<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookDetail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogCoverStorage
{
    public function maxKilobytes(): int
    {
        $size = strtoupper(trim((string) config('settings.book_covers.max_size', '5MB')));

        return max(1, (int) ((float) $size * (str_ends_with($size, 'GB') ? 1048576 : (str_ends_with($size, 'MB') || str_ends_with($size, 'M') ? 1024 : 1))));
    }

    public function validateUpload(mixed $upload): void
    {
        Validator::make(['coverImage' => $upload], ['coverImage' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:'.$this->maxKilobytes(), 'dimensions:max_width=6000,max_height=6000']])->validate();
    }

    public function stageBytes(Account $actor, string $bytes): array
    {
        abort_unless(! $actor->isDeactivated() && ($actor->can('create', Book::class) || $actor->can('update', Book::class)), 403);
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
            || strlen($bytes) > $this->maxKilobytes() * 1024 || $info[0] > 6000 || $info[1] > 6000) {
            throw ValidationException::withMessages(['coverImage' => 'The cover must be a supported image within the upload limits.']);
        }
        $path = 'catalog-covers/'.$actor->id.'/'.Str::uuid().'.image';
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new \RuntimeException('Could not stage the cover.');
        }

        return [
            'reference' => Crypt::encryptString(json_encode(['actor' => $actor->id, 'path' => $path, 'expires' => now()->addHour()->timestamp], JSON_THROW_ON_ERROR)),
            'preview' => 'data:'.$info['mime'].';base64,'.base64_encode($bytes),
        ];
    }

    /** Returns only a newly generated public basename, never a client-supplied path. */
    public function prepare(Account $actor, mixed $cover): ?string
    {
        if ($cover === null || $cover === '') {
            return null;
        }
        if ($cover instanceof UploadedFile) {
            $this->validateUpload($cover);
            $bytes = file_get_contents($cover->getRealPath());
        } elseif (is_string($cover)) {
            try {
                $draft = json_decode(Crypt::decryptString($cover), true, 512, JSON_THROW_ON_ERROR);
                $prefix = 'catalog-covers/'.$actor->id.'/';
                if (($draft['actor'] ?? null) !== $actor->id || ($draft['expires'] ?? 0) <= now()->timestamp
                    || ! preg_match('#^'.preg_quote($prefix, '#').'[a-f0-9-]{36}\.image$#D', $draft['path'] ?? '')) {
                    throw new \RuntimeException('Invalid draft');
                }
                $bytes = Storage::disk('local')->get($draft['path']);
            } catch (\Throwable $exception) {
                throw ValidationException::withMessages(['coverImage' => 'This cover draft is invalid or expired. Retrieve or upload the cover again.']);
            }
        } else {
            throw ValidationException::withMessages(['coverImage' => 'Upload a valid cover image.']);
        }
        $name = 'cover_'.Str::uuid().'.webp';
        $stored = Image::fromBytes($bytes)->toWebp()->quality(85)->storeAs('book_cover', $name, 'public');
        if (! $stored) {
            throw new \RuntimeException('Could not store the cover.');
        }

        return $name;
    }

    public function discard(?string $name): void
    {
        if (! $name || basename($name) !== $name) {
            return;
        }
        try {
            if (! BookDetail::withTrashed()->where('cover_image', $name)->exists()
                && ! Storage::disk('public')->delete('book_cover/'.$name)) {
                throw new \RuntimeException('Cover cleanup failed.');
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** Expired private drafts only. Referenced public covers are never scanned here. */
    public function pruneDrafts(): int
    {
        $disk = Storage::disk('local');
        $removed = 0;
        foreach ($disk->allFiles('catalog-covers') as $path) {
            if (! preg_match('#^catalog-covers/[0-9]+/[a-f0-9-]{36}\.image$#D', $path)) {
                continue;
            }
            if ($disk->lastModified($path) < now()->subHours(2)->timestamp && $disk->delete($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
