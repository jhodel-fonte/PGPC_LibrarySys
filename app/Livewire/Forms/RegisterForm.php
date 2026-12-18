<?php

namespace App\Livewire\Forms;

use App\Models\Account;
use App\Models\Student;
use App\Services\RegistrationService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

class RegisterForm extends Form
{
    public string $student_id_number = '';

    public string $first_name = '';

    public ?string $middle_name = '';

    public string $last_name = '';

    public string $program = '';

    public string $year_level = '';

    public string $email = '';

    public ?string $contact_num = '';

    public string $username = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $terms = false;

    /**
     * Validation rules for student registration.
     */
    public function rules(): array
    {
        return app(RegistrationService::class)->rules();
    }

    /**
     * Custom validation messages.
     */
    public function messages(): array
    {
        return [
            'password.min' => 'The password must be at least 8 characters.',
            'password.same' => 'The password confirmation does not match.',
            'terms.accepted' => 'You must agree to the Terms of Service and Privacy Policy.',
        ];
    }

    /**
     * Custom validation attribute names.
     */
    public function validationAttributes(): array
    {
        return [
            'student_id_number' => 'Student ID number',
            'first_name' => 'first name',
            'middle_name' => 'middle name',
            'last_name' => 'last name',
            'program' => 'program',
            'year_level' => 'year level',
            'email' => 'email address',
            'contact_num' => 'contact number',
            'username' => 'username',
            'password' => 'password',
            'terms' => 'terms of service',
        ];
    }

    /**
     * Store the new registered student account.
     */
    public function store(): Account
    {
        try {
            return app(RegistrationService::class)->register($this->all());
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors['form.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }
}
