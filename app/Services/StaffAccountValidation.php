<?php

namespace App\Services;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class StaffAccountValidation
{
    public function studentCreate(array $input): array
    {
        $maxSetting = config('settings.user_images.max_size', config('settings.user_image_max_size', '5MB'));
        $maxKb = $this->parseSizeToKilobytes($maxSetting);
        $currentYear = (int) date('Y');

        return [
            // Personal Information
            'firstName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'middleName' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'lastName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'gender' => ['required', 'string', Rule::in(['Male', 'Female'])],
            'dateOfBirth' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($currentYear) {
                    if ($value === null || $value === '') {
                        return;
                    }

                    $parts = $this->parseMonthYear((string) $value);
                    if ($parts === null) {
                        $fail('Date of Birth must be a valid month and year (e.g. 05-2004).');

                        return;
                    }

                    [$month, $year] = $parts;
                    if ($year < 1920 || $year > $currentYear || ($year === $currentYear && $month > (int) date('n'))) {
                        $fail('Date of Birth must be between 1920 and the current month.');
                    }
                },
            ],
            'contactNum' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:accounts,email'],

            // Academic & Enrollment Details
            'schoolIdNumber' => ['required', 'string', 'max:50', 'unique:students,school_id_number'],
            'program' => ['required', 'string', Rule::in($this->allowedPrograms())],
            'yearLevel' => ['required', 'string', Rule::in(['1st Year', '2nd Year', '3rd Year', '4th Year'])],
            'enrollmentStatus' => ['nullable', 'string', Rule::in(['Regular', 'Irregular', 'Transferee', 'Returnee'])],
            'enrollmentYear' => ['required', 'digits:4', 'integer', 'between:2000,'.($currentYear + 1)],
            'libraryStatus' => ['required', 'exists:library_statuses,id'],

            // Remarks & Profile Picture
            'note' => ['nullable', 'string', 'max:300'],
            'photo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', "max:{$maxKb}"],
        ];
    }

    public function studentUpdate(array $input): array
    {
        $maxSetting = config('settings.user_images.max_size', config('settings.user_image_max_size', '5MB'));
        $maxKb = $this->parseSizeToKilobytes($maxSetting);
        $currentYear = (int) date('Y');

        return [
            // Personal Information
            'firstName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'middleName' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'lastName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'gender' => ['required', 'string', Rule::in(['Male', 'Female'])],
            'dateOfBirth' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($currentYear) {
                    if ($value === null || $value === '') {
                        return;
                    }

                    $parts = $this->parseMonthYear((string) $value);
                    if ($parts === null) {
                        $fail('Date of Birth must be a valid month and year (e.g. 05-2004).');

                        return;
                    }

                    [$month, $year] = $parts;
                    if ($year < 1920 || $year > $currentYear || ($year === $currentYear && $month > (int) date('n'))) {
                        $fail('Date of Birth must be between 1920 and the current month.');
                    }
                },
            ],
            'contactNum' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('accounts', 'email')->ignore($input['userId'])],

            // Academic & Enrollment Details
            'schoolIdNumber' => ['required', 'string', 'max:50', Rule::unique('students', 'school_id_number')->ignore($input['studentId'])],
            'program' => ['required', 'string', Rule::in($this->allowedPrograms())],
            'yearLevel' => ['required', 'string', Rule::in(['1st Year', '2nd Year', '3rd Year', '4th Year'])],
            'enrollmentStatus' => ['nullable', 'string', Rule::in(['Regular', 'Irregular', 'Transferee', 'Returnee'])],
            'enrollmentYear' => ['required', 'digits:4', 'integer', 'between:2000,'.($currentYear + 1)],
            'libraryStatus' => ['required', 'exists:library_statuses,id'],

            // Remarks & Profile Picture
            'note' => ['nullable', 'string', 'max:300'],
            'photo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', "max:{$maxKb}"],
        ];
    }

    public function librarianCreate(array $input): array
    {
        $maxSetting = config('settings.user_images.max_size', config('settings.user_image_max_size', '5MB'));
        $maxKb = $this->parseSizeToKilobytes($maxSetting);

        return [
            // Personal Information
            'firstName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'middleName' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'lastName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'contactNum' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:accounts,email'],

            // Staff Identification & Role
            'schoolIdNumber' => ['required', 'string', 'max:50', 'unique:librarians,school_id_number'],
            'role' => ['required', 'string', Rule::in(['librarian', 'librarian_head', 'head_librarian'])],
            'permissions' => ['array'],
            'permissions.*' => ['boolean'],

            // Profile Picture
            'photo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', "max:{$maxKb}"],
        ];
    }

    public function librarianUpdate(array $input): array
    {
        $maxSetting = config('settings.user_images.max_size', config('settings.user_image_max_size', '5MB'));
        $maxKb = $this->parseSizeToKilobytes($maxSetting);

        return [
            // Personal Information
            'firstName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'middleName' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'lastName' => ['required', 'string', 'max:100', 'regex:/^[\pL\s\-.\']+$/u'],
            'contactNum' => ['nullable', 'string', 'regex:/^[0-9+\-\s()]{7,20}$/'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('accounts', 'email')->ignore($input['userId'])],

            // Staff Identification & Role
            'schoolIdNumber' => ['required', 'string', 'max:50', Rule::unique('librarians', 'school_id_number')->ignore($input['librarianId'])],
            'role' => ['required', 'string', Rule::in(['librarian', 'librarian_head', 'head_librarian'])],
            'permissions' => ['array'],
            'permissions.*' => ['boolean'],

            // Profile Picture
            'photo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', "max:{$maxKb}"],
        ];
    }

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

    protected function allowedPrograms(): array
    {
        return collect(config('settings.college.programs', []))
            ->map(fn ($name, $code) => "{$code} - {$name}")
            ->values()
            ->all();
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

    public function formatOnly(array $rules): array
    {
        foreach ($rules as $field => $entries) {
            $rules[$field] = array_values(array_filter((array) $entries, fn ($rule) => ! ($rule instanceof Unique) && ! ($rule instanceof Exists)
                && (! is_string($rule) || (! str_starts_with($rule, 'unique:') && ! str_starts_with($rule, 'exists:')))));
        }

        return $rules;
    }

    public function normalizeBirth(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        $parts = $this->parseMonthYear($value);

        return $parts ? sprintf('%02d-%04d', $parts[0], $parts[1]) : null;
    }

    public function formErrors(ValidationException $exception): array
    {
        $map = ['first_name' => 'firstName', 'middle_name' => 'middleName', 'last_name' => 'lastName', 'contact_num' => 'contactNum', 'school_id_number' => 'schoolIdNumber', 'date_of_birth' => 'dateOfBirth', 'year_level' => 'yearLevel', 'enrollment_status' => 'enrollmentStatus', 'enrollment_year' => 'enrollmentYear', 'library_status_id' => 'libraryStatus', 'image_url' => 'photo'];
        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $errors[$map[$field] ?? $field] = $messages;
        }

        return $errors;
    }

    public function permissions(array $permissions): array
    {
        if (array_key_exists('manage_circulation', $permissions)) {
            foreach (['view_circulation', 'borrow_book', 'return_book'] as $name) {
                $permissions[$name] = (bool) $permissions['manage_circulation'];
            }
        }

        return $permissions;
    }
}
