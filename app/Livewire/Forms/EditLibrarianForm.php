<?php

namespace App\Livewire\Forms;

use App\Models\Account;
use App\Models\Role;
use App\Queries\AccountProfiles;
use App\Services\EmployeeRoleService;
use App\Services\StaffAccountEditor;
use App\Services\StaffAccountValidation;
use App\Traits\SanitizesRequestInput;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EditLibrarianForm extends Component
{
    use SanitizesRequestInput, WithFileUploads;

    #[Locked]
    public int|string $userId;

    #[Locked]
    public ?int $librarianId = null;

    // Personal Information
    public string $firstName = '';

    public ?string $middleName = '';

    public string $lastName = '';

    public ?string $contactNum = '';

    // Account & Credentials
    public string $email = '';

    public string $schoolIdNumber = '';

    // Role & Permissions
    public string $role = '';

    public array $permissions = [
        // Cataloging
        'view_catalog' => false,
        'create_book' => false,
        'edit_book' => false,
        'delete_book' => false,
        'manage_catalog' => false,

        // Circulation Desk
        'manage_circulation' => false,
        'manage_fines' => false,

        // User Administration
        'view_students' => false,
        'create_students' => false,
        'edit_students' => false,
        'delete_students' => false,
        'manage_users' => false,
        'manage_librarian' => false,

        // System & Reports
        'view_reports' => false,
        'manage_system' => false,
    ];

    // Profile Photo
    public $photo = null;

    public ?string $existingPhotoUrl = null;

    public bool $removeExistingPhoto = false;

    // UI state
    public string $errorMessage = '';

    public function mount($userId): void
    {
        $this->userId = $userId;
        $account = app(AccountProfiles::class)->editable(auth()->user(), (int) $this->userId, 'librarian');
        $librarian = $account->librarian;

        if (! $librarian) {
            abort(404, 'Librarian record not found for this user account.');
        }

        if (($account->trashed() || $librarian->trashed()) && ! EmployeeRoleService::isAdmin()) {
            abort(404, 'Librarian record not found for this user account.');
        }

        $this->authorize('update', $librarian);

        $this->librarianId = $librarian->id;
        $this->firstName = $librarian->first_name ?? '';
        $this->middleName = $librarian->middle_name ?? '';
        $this->lastName = $librarian->last_name ?? '';
        $this->contactNum = $librarian->contact_num ?? '';
        $this->email = $account->email ?? '';
        $this->schoolIdNumber = $librarian->school_id_number ?? '';
        $rawImage = $librarian->getRawOriginal('image_url');
        $this->existingPhotoUrl = $rawImage ? $librarian->image_url : null;

        // Determine role key
        $roleName = $account->role?->name ?? 'Librarian';
        $this->role = ($roleName === 'Head Librarian') ? 'head_librarian' : 'librarian';

        // Load permissions from presets
        $presets = config('settings.librarian_role_permission', []);
        $roleKey = ($this->role === 'head_librarian' || $this->role === 'librarian_head') ? 'librarian_head' : $this->role;
        $allowed = $presets[$roleKey] ?? $presets[$this->role] ?? [];
        foreach (array_keys($this->permissions) as $key) {
            $this->permissions[$key] = in_array($key, $allowed, true);
        }

        // Overlay custom stored permissions
        foreach ($account->permissions as $perm) {
            if (array_key_exists($perm->name, $this->permissions)) {
                $this->permissions[$perm->name] = (bool) $perm->pivot->is_allowed;
            }
        }
    }

    public function rules(): array
    {
        $validation = app(StaffAccountValidation::class);

        return $validation->formatOnly($validation->librarianUpdate($this->all()));
    }

    protected function messages(): array
    {
        return [
            'schoolIdNumber.required' => 'The Employee ID Number is required.',
            'schoolIdNumber.unique' => 'This Employee ID Number is already registered.',
            'email.required' => 'An email address is required.',
            'email.email' => 'Please provide a valid email address.',
            'email.unique' => 'This email address is already associated with an existing account.',
            'firstName.required' => 'First Name is required.',
            'firstName.regex' => 'First Name may only contain letters, spaces, hyphens, and apostrophes.',
            'middleName.regex' => 'Middle Name may only contain letters, spaces, hyphens, and apostrophes.',
            'lastName.required' => 'Last Name is required.',
            'lastName.regex' => 'Last Name may only contain letters, spaces, hyphens, and apostrophes.',
            'contactNum.regex' => 'Please enter a valid contact number format.',
            'role.required' => 'Please select a User Type (Librarian or Head Librarian).',
            'role.in' => 'The selected User Type is invalid.',
            'photo.image' => 'The uploaded file must be a valid image (PNG, JPG, or WEBP).',
            'photo.mimes' => 'The profile photo must be a file of type: png, jpg, jpeg, webp.',
            'photo.max' => 'The profile picture size cannot exceed 5MB.',
        ];
    }

    protected function sanitizeInputs(): void
    {
        $this->firstName = (string) $this->cleanString($this->firstName);
        $this->middleName = $this->cleanString($this->middleName, nullable: true);
        $this->lastName = (string) $this->cleanString($this->lastName);
        $this->contactNum = $this->cleanString($this->contactNum, nullable: true);
        $this->email = (string) $this->cleanString($this->email);
        $this->schoolIdNumber = (string) $this->cleanString($this->schoolIdNumber);
        $this->role = (string) $this->cleanString($this->role);
    }

    public function updated($propertyName): void
    {
        if (in_array($propertyName, ['schoolIdNumber', 'email'], true)) {
            return;
        }

        $this->validateOnly($propertyName);
    }

    public function updatedRole($value): void
    {
        $roleKey = ($value === 'head_librarian' || $value === 'librarian_head') ? 'librarian_head' : $value;
        $presets = config('settings.librarian_role_permission', []);
        $allowed = $presets[$roleKey] ?? $presets[$value] ?? [];

        foreach (array_keys($this->permissions) as $key) {
            $this->permissions[$key] = in_array($key, $allowed, true);
        }
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->existingPhotoUrl = null;
        $this->removeExistingPhoto = true;
        $this->resetErrorBag('photo');
    }

    public function save()
    {
        $this->errorMessage = '';
        try {
            $account = app(StaffAccountEditor::class)->updateLibrarian(auth()->user(), (int) $this->userId, $this->all());
            session()->flash('status', 'Profile updated successfully.');
            session()->flash('successMessage', 'Profile updated successfully.');

            return $this->redirect(route(EmployeeRoleService::getRoutePrefix().'user-details', $account->encrypted_id), navigate: true);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->dispatch('open-modal', title: 'Please review the form', message: $exception->validator->errors()->first(), type: 'error', options: ['showCancelButton' => false, 'confirmButtonText' => 'OK']);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'The account could not be saved. Please try again.';
            $this->dispatch('toast', message: $this->errorMessage, type: 'error');
        }
    }

    protected function parseSizeToKilobytes(string $size): int
    {
        $size = trim(strtoupper($size));
        if (str_ends_with($size, 'MB')) {
            return (int) substr($size, 0, -2) * 1024;
        }
        if (str_ends_with($size, 'KB')) {
            return (int) substr($size, 0, -2);
        }
        if (str_ends_with($size, 'M')) {
            return (int) substr($size, 0, -1) * 1024;
        }
        if (str_ends_with($size, 'K')) {
            return (int) substr($size, 0, -1);
        }

        return is_numeric($size) ? (int) $size : 5120;
    }

    #[Computed]
    public function encryptedId(): string
    {
        return Account::encodeId($this->userId);
    }

    public function render()
    {
        return view('livewire.forms.edit-librarian-form');
    }
}
