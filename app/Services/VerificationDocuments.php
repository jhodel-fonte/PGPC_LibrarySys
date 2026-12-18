<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VerificationDocuments
{
    public function submit(Account $actor, string $type, ?UploadedFile $upload, ?string $capture): void
    {
        AuditTrail::forActor($actor, fn () => $this->performSubmit($actor, $type, $upload, $capture), 'VerificationDocuments.submit');
    }

    private function performSubmit(Account $actor, string $type, ?UploadedFile $upload, ?string $capture): void
    {
        $this->eligible($actor);
        Validator::make(['documentType' => $type, 'uploadedFile' => $upload, 'capturedImageBase64' => $capture], [
            'documentType' => 'required|in:school_id,cor,enrollment_form',
            'uploadedFile' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
            'capturedImageBase64' => 'nullable|string|max:7000000',
        ])->validate();
        if (! $upload && ! $capture) {
            throw ValidationException::withMessages(['uploadedFile' => 'Upload a document or capture a photo.']);
        }

        $path = 'verifications/students/'.Str::uuid();
        if ($upload) {
            $path .= '.'.$upload->guessExtension();
            $path = $upload->storeAs(dirname($path), basename($path), 'local');
            if (! $path) {
                throw new \RuntimeException('The document could not be saved.');
            }
        } else {
            if (! preg_match('/^data:image\/(?:jpeg|jpg|png|webp);base64,(.+)$/i', $capture, $match)) {
                throw ValidationException::withMessages(['uploadedFile' => 'Invalid camera image.']);
            }
            $binary = base64_decode($match[1], true);
            $info = $binary !== false ? @getimagesizefromstring($binary) : false;
            if (! $info || strlen($binary) > 5 * 1024 * 1024 || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw ValidationException::withMessages(['uploadedFile' => 'Provide a valid camera image of up to 5MB.']);
            }
            $path .= '.'.match ($info['mime']) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', default => 'webp'
            };
            if (! Storage::disk('local')->put($path, $binary)) {
                throw new \RuntimeException('The photo could not be saved.');
            }
        }

        try {
            $oldPath = AuditTrail::transaction('Verification submitted', function () use ($actor, $type, $path) {
                $student = Student::where('account_id', $actor->id)->lockForUpdate()->firstOrFail();
                $account = Account::lockForUpdate()->findOrFail($actor->id);
                $account->setRelation('student', $student);
                $this->eligible($account);
                $old = $student->verification_document_path;
                $student->update(['verification_document_path' => $path, 'verification_document_type' => $type,
                    'verification_submitted_at' => now(), 'verification_remarks' => null]);
                $account->update(['status_id' => 4]);

                return $old;
            });
        } catch (\Throwable $e) {
            $this->remove('local', $path);
            throw $e;
        }
        if ($oldPath && $oldPath !== $path && $this->safePath($oldPath)) {
            $this->remove('local', $oldPath);
            $this->remove('public', $oldPath);
        }
    }

    public function safePath(?string $path): bool
    {
        return is_string($path) && str_starts_with($path, 'verifications/students/')
            && ! str_contains($path, '..') && ! str_contains($path, '\\');
    }

    public function remove(string $disk, string $path): void
    {
        try {
            if (Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->delete($path)) {
                throw new \RuntimeException('File cleanup failed.');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function eligible(Account $account): void
    {
        abort_unless($account->isStudent() && ! $account->isDeactivated() && $account->student, 403);
        abort_if($account->isApprovedStudent() || $account->student->contact_verification_required, 403);
        abort_if($account->hasSubmittedVerificationDocument() && (int) $account->status_id !== 5, 403);
    }
}
