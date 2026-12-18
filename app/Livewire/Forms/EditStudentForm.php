<?php

namespace App\Livewire\Forms;

use App\Models\Account;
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

class EditStudentForm extends Component
{
    use SanitizesRequestInput, WithFileUploads;

    #[Locked]
    public int|string $userId;

    #[Locked]
    public ?int $studentId = null;

    // Personal Information
    public string $firstName = '';

    public ?string $middleName = '';

    public string $lastName = '';

    public string $gender = '';

    public ?string $dateOfBirth = '';

    public ?string $contactNum = '';

    public string $email = '';

    // Academic & Enrollment Details
    public string $schoolIdNumber = '';

    public string $program = '';

    public string $yearLevel = '';

    public ?string $enrollmentStatus = 'Regular';

    public string $enrollmentYear = '';

    public string $libraryStatus = '1';

    // Remarks & Photo
    public ?string $note = '';

    public $photo = null;

    public ?string $existingPhotoUrl = null;

    public bool $removeExistingPhoto = false;

    // UI state
    public string $errorMessage = '';

    public function mount($userId): void
    {
        $this->userId = $userId;
        $account = app(AccountProfiles::class)->editable(auth()->user(), (int) $this->userId, 'student');
        $student = $account->student;

        if (! $student) {
            abort(404, 'Student record not found for this user account.');
        }

        $this->authorize('update', $student);

        $this->studentId = $student->id;
        $this->firstName = $student->first_name ?? '';
        $this->middleName = $student->middle_name ?? '';
        $this->lastName = $student->last_name ?? '';
        $this->gender = $student->gender ? ucfirst(strtolower($student->gender)) : '';
        $this->contactNum = $student->contact_num ?? '';
        $this->email = $account->email ?? '';
        $this->schoolIdNumber = $student->school_id_number ?? '';
        $this->program = $student->program ?? '';
        $this->yearLevel = $student->year_level ?? '';
        $this->enrollmentStatus = $student->enrollment_status ?? 'Regular';
        $this->enrollmentYear = (string) ($student->enrollment_year ?? date('Y'));
        $this->libraryStatus = (string) ($student->library_status_id ?? '1');
        $this->note = $student->note ?? '';
        $rawImage = $student->getRawOriginal('image_url');
        $this->existingPhotoUrl = $rawImage ? $student->image_url : null;

        // Convert MM-YYYY to YYYY-MM for the datepicker if needed
        if ($student->date_of_birth) {
            if (preg_match('/^(\d{2})-(\d{4})$/', $student->date_of_birth, $m)) {
                $this->dateOfBirth = "{$m[2]}-{$m[1]}";
            } else {
                $this->dateOfBirth = $student->date_of_birth;
            }
        }
    }

    /**
     * Parse a month/year value into [month, year].
     * Accepts YYYY-MM (TallStackUI month-year-only output), YYYY-MM-DD, or MM-YYYY.
     */
    protected function parseMonthYear(string $value): ?array
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/', $value, $m)) {
            return [(int) $m[2], (int) $m[1]];
        }

        if (preg_match('/^(0[1-9]|1[0-2])-(\d{4})$/', $value, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        return null;
    }

    /**
     * Normalize date of birth to the stored MM-YYYY format.
     */
    protected function normalizedDateOfBirth(): ?string
    {
        if (empty($this->dateOfBirth)) {
            return null;
        }

        $parts = $this->parseMonthYear($this->dateOfBirth);

        return $parts ? sprintf('%02d-%04d', $parts[0], $parts[1]) : null;
    }

    protected function allowedPrograms(): array
    {
        return collect(config('settings.college.programs', []))
            ->map(fn ($name, $code) => "{$code} - {$name}")
            ->values()
            ->all();
    }

    public function rules(): array
    {
        $validation = app(StaffAccountValidation::class);

        return $validation->formatOnly($validation->studentUpdate($this->all()));
    }

    protected function messages(): array
    {
        return [
            'schoolIdNumber.required' => 'School ID Number is required.',
            'schoolIdNumber.unique' => 'This School ID Number is already registered.',
            'email.required' => 'An email address is required.',
            'email.email' => 'Please provide a valid email address.',
            'email.unique' => 'This email address is already associated with an existing account.',
            'firstName.required' => 'First Name is required.',
            'firstName.regex' => 'First Name may only contain letters, spaces, hyphens, and apostrophes.',
            'middleName.regex' => 'Middle Name may only contain letters, spaces, hyphens, and apostrophes.',
            'lastName.required' => 'Last Name is required.',
            'lastName.regex' => 'Last Name may only contain letters, spaces, hyphens, and apostrophes.',
            'gender.required' => 'Please select a gender.',
            'gender.in' => 'Gender must be either Male or Female.',
            'contactNum.regex' => 'Please enter a valid contact number format.',
            'program.required' => 'Please select a degree program.',
            'program.in' => 'The selected degree program is invalid.',
            'yearLevel.required' => 'Please select a year level.',
            'yearLevel.in' => 'The selected year level is invalid.',
            'enrollmentStatus.in' => 'The selected enrollment status is invalid.',
            'enrollmentYear.required' => 'Enrollment Year is required.',
            'enrollmentYear.digits' => 'Enrollment Year must be a 4-digit year.',
            'enrollmentYear.between' => 'Enrollment Year must be between 2000 and next year.',
            'libraryStatus.required' => 'Please select a library standing.',
            'libraryStatus.exists' => 'The selected library standing is invalid.',
            'note.max' => 'Notes and remarks cannot exceed 300 characters.',
            'photo.image' => 'The uploaded file must be a valid image (PNG, JPG, or WEBP).',
            'photo.mimes' => 'The profile picture must be a file of type: png, jpg, jpeg, webp.',
            'photo.max' => 'The profile picture size cannot exceed 5MB.',
        ];
    }

    protected function sanitizeInputs(): void
    {
        $this->firstName = (string) $this->cleanString($this->firstName);
        $this->middleName = $this->cleanString($this->middleName, nullable: true);
        $this->lastName = (string) $this->cleanString($this->lastName);
        $this->gender = (string) $this->cleanString($this->gender);
        $this->dateOfBirth = $this->cleanString($this->dateOfBirth, nullable: true);
        $this->contactNum = $this->cleanString($this->contactNum, nullable: true);
        $this->email = (string) $this->cleanString($this->email);
        $this->schoolIdNumber = (string) $this->cleanString($this->schoolIdNumber);
        $this->program = (string) $this->cleanString($this->program);
        $this->yearLevel = (string) $this->cleanString($this->yearLevel);
        $this->enrollmentStatus = $this->cleanString($this->enrollmentStatus, nullable: true);
        $this->enrollmentYear = (string) $this->cleanString($this->enrollmentYear);
        $this->libraryStatus = (string) $this->cleanString($this->libraryStatus);
        $this->note = $this->cleanString($this->note, nullable: true);
    }

    public function updated($propertyName): void
    {
        if (in_array($propertyName, ['schoolIdNumber', 'email'], true)) {
            return;
        }

        $this->validateOnly($propertyName);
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
            $account = app(StaffAccountEditor::class)->updateStudent(auth()->user(), (int) $this->userId, $this->all());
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
        return view('livewire.forms.edit-student-form');
    }
}
