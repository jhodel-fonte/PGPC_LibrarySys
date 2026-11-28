<?php

namespace App\Livewire\Pages\Auth;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.register-auth')]
class Verify extends Component
{
    use WithFileUploads;

    public string $documentType = 'school_id';
    public $uploadedFile = null;
    public ?string $capturedImageBase64 = null;

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            $this->redirect(route('login'), navigate: false);
            return;
        }

        if (! $user->isStudent()) {
            $roleName = strtolower(str_replace(' ', '', $user->role?->name ?? ''));
            $this->redirect($roleName === 'admin' ? route('admin.dashboard') : route('librarian.dashboard'), navigate: false);
            return;
        }

        if ($user->student?->contact_verification_required) {
            $this->redirect(route('student.contact.verify'), navigate: false);
            return;
        }

        if ($user->isApprovedStudent()) {
            $this->redirect(route('student.dashboard'), navigate: false);
            return;
        }

        // If the student already uploaded a document and is waiting for approval (status 4),
        // redirect to the registration status page (cannot replace document while waiting).
        $isRejected = (int) $user->status_id === 5 || strtolower($user->status?->status_name ?? '') === 'not approved';
        if ($user->hasSubmittedVerificationDocument() && ! $isRejected) {
            $this->redirect(route('verification.status'), navigate: false);
            return;
        }

        if ($user->student?->verification_document_type) {
            $this->documentType = $user->student->verification_document_type;
        }
    }

    public function submitVerification(): void
    {
        $actor = Auth::user();
        abort_unless($actor, 403);
        try {
            app(\App\Services\VerificationDocuments::class)->submit($actor, $this->documentType, $this->uploadedFile, $this->capturedImageBase64);
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('uploadedFile', 'The document could not be saved. Please try again.');
            return;
        }
        $this->redirect(route('verification.status'), navigate: true);
    }

    public function render()
    {
        return view('livewire.pages.auth.verify');
    }
}
