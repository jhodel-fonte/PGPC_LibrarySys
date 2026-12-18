<?php

namespace App\Livewire\Forms;

use App\Models\Student;
use App\Services\EmployeeRoleService;
use App\Services\StaffAccountCreator;
use App\Services\StaffAccountValidation;
use App\Traits\SanitizesRequestInput;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AddUserForm extends Component
{
    use SanitizesRequestInput, WithFileUploads;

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

    // UI state
    public string $errorMessage = '';

    public function mount(): void
    {
        $this->authorize('create', Student::class);

        $this->enrollmentYear = (string) date('Y');
        $this->enrollmentStatus = 'Regular';
        $this->libraryStatus = '1';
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

        return $validation->formatOnly($validation->studentCreate($this->all()));
    }

    protected function messages(): array
    {
        return [
            'schoolIdNumber.required' => 'The School ID Number is required.',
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
            'gender.in' => 'The selected gender is invalid.',
            'contactNum.regex' => 'Please enter a valid contact number format.',
            'program.required' => 'Please select a valid Degree Program.',
            'program.in' => 'The selected Degree Program is invalid.',
            'yearLevel.required' => 'Please select a Year Level.',
            'yearLevel.in' => 'The selected Year Level is invalid.',
            'enrollmentStatus.in' => 'The selected Enrollment Status is invalid.',
            'enrollmentYear.required' => 'Enrollment Year is required.',
            'enrollmentYear.digits' => 'Enrollment Year must be a 4-digit year.',
            'enrollmentYear.between' => 'Enrollment Year must be between 2000 and '.(date('Y') + 1).'.',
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
        $this->gender = (string) $this->cleanString($this->gender);
        $this->dateOfBirth = $this->cleanString($this->dateOfBirth, nullable: true);
        $this->contactNum = $this->cleanString($this->contactNum, nullable: true);
        $this->email = (string) $this->cleanString($this->email);
        $this->schoolIdNumber = (string) $this->cleanString($this->schoolIdNumber);
        $this->program = (string) $this->cleanString($this->program);
        $this->yearLevel = (string) $this->cleanString($this->yearLevel);
        $this->enrollmentStatus = $this->cleanString($this->enrollmentStatus, nullable: true) ?? 'Regular';
        $this->enrollmentYear = (string) $this->cleanString($this->enrollmentYear);
        $this->note = $this->cleanString($this->note, nullable: true);
    }

    protected function trimInputs(): void
    {
        $this->sanitizeInputs();
    }

    public function updated($propertyName): void
    {
        // Don't validate unique fields live to avoid database oracles/overload
        if (in_array($propertyName, ['schoolIdNumber', 'email'], true)) {
            return;
        }

        $this->validateOnly($propertyName);
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->resetErrorBag('photo');
    }

    public function clearForm(): void
    {
        $this->reset([
            'firstName',
            'middleName',
            'lastName',
            'gender',
            'dateOfBirth',
            'contactNum',
            'email',
            'schoolIdNumber',
            'program',
            'yearLevel',
            'note',
            'photo',
            'errorMessage',
        ]);

        $this->enrollmentStatus = 'Regular';
        $this->enrollmentYear = (string) date('Y');
        $this->libraryStatus = '1';
        $this->resetErrorBag();
    }

    public function save()
    {
        $this->errorMessage = '';
        try {
            $profile = app(StaffAccountCreator::class)->createStudent(auth()->user(), $this->all());
            session()->flash('status', 'Student account created successfully.');
            session()->flash('successMessage', 'Student account created successfully.');

            return $this->redirect(route(EmployeeRoleService::getRoutePrefix().'user-management'), navigate: true);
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

    private function parseSizeToKilobytes(string $size): int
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

    public function render()
    {
        return view('livewire.forms.add-user-form');
    }
}
