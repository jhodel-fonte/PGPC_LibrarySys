<?php

namespace App\Livewire\Forms;

use App\Services\AuthenticationService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Form;

class LoginForm extends Form
{
    #[Validate('required|string', message: 'Please enter your username, email or student ID.')]
    public string $email = '';

    #[Validate('required|string', message: 'Please enter your password.')]
    public string $password = '';

    #[Validate('boolean')]
    public bool $remember = false;

    #[Validate('required|string', message: 'Please complete the Cloudflare security verification.')]
    public string $turnstileToken = '';

    public function rules(): array
    {
        $turnstileRule = app()->environment('testing')
            ? 'nullable|string'
            : 'required|string';

        return [
            'email' => 'required|string',
            'password' => 'required|string',
            'remember' => 'boolean',
            'turnstileToken' => $turnstileRule,
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Please enter your username, email or student ID.',
            'password.required' => 'Please enter your password.',
            'turnstileToken.required' => 'Please complete the Cloudflare security verification.',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials with role filtering.
     *
     * @param  array<string>  $allowedRoles
     *
     * @throws ValidationException
     */
    public function authenticate(array $allowedRoles = []): void
    {
        $this->validate();
        app(AuthenticationService::class)->authenticate($this->only(['email', 'password', 'remember', 'turnstileToken']), $allowedRoles);
    }

    /**
     * Ensure the authentication request is not rate limited.
     */

    /**
     * Get the authentication rate limiting throttle key.
     */
}
