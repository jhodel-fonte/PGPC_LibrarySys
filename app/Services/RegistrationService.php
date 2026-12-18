<?php

namespace App\Services;

use App\Models\Account;
use App\Models\RegistrationEmailBlocklist;
use App\Models\Role;
use App\Models\Student;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RegistrationService
{
    public function rules(): array
    {
        RegistrationEmailBlocklist::removeExpired();

        return [
            'student_id_number' => ['required', 'string', 'max:50', 'unique:students,school_id_number'],
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'program' => ['required', 'string', Rule::in(array_keys(config('settings.college.programs', [])))],
            'year_level' => ['required', 'string', 'in:1st Year,2nd Year,3rd Year,4th Year'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                'unique:accounts,email',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $google = session('google_auth');
                    if ($google && (($google['email_verified'] ?? false) !== true || empty($google['id']) || ! hash_equals(strtolower(trim((string) ($google['email'] ?? ''))), strtolower(trim((string) $value))))) {
                        $fail('Use the verified email from your connected Google account, or disconnect Google.');
                    }
                },
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (RegistrationEmailBlocklist::isBlocked((string) $value)) {
                        $days = (int) config('settings.registration.email_block_days', 3);
                        $fail("This email is temporarily blocked from registration. Please try again after {$days} days.");
                    }
                },
            ],
            'contact_num' => ['required', 'string', 'max:20', function ($attribute, $value, $fail) {
                if (! app(SmsService::class)->formatPhoneNumber($value)) {
                    $fail('Enter a valid Philippine mobile number.');
                }
            }],
            'username' => ['required', 'string', 'min:3', 'max:50', 'unique:accounts,username'],
            'password' => [
                'required',
                'string',
                'min:8',
                function ($attribute, $value, $fail) {
                    if (! preg_match('/[A-Z]/', $value)) {
                        $fail('The password must contain at least one capital letter.');
                    }
                    if (! preg_match('/[0-9]/', $value)) {
                        $fail('The password must contain at least one number.');
                    }
                },
                'same:password_confirmation',
            ],
            'terms' => ['accepted'],
        ];
    }

    public function register(array $input): Account
    {
        $input = array_replace(['middle_name' => null, 'contact_num' => null], $input);
        Validator::make($input, $this->rules())->validate();

        return AuditTrail::forActor(null, fn () => AuditTrail::transaction('Student registered', function () use ($input) {
            $studentRoleId = Role::where('name', 'Student')->value('id') ?? 4;
            $googleAuth = session('google_auth');

            $account = Account::create([
                'username' => trim($input['username']),
                'email' => strtolower(trim($input['email'])),
                'password_hash' => Hash::make($input['password']),
                'role_id' => $studentRoleId,
                'status_id' => 4, // Pending verification & admin/librarian approval
                'provider' => $googleAuth ? 'google' : null,
                'provider_id' => $googleAuth['id'] ?? null,
                'is_email_verified' => ! empty($googleAuth),
                'email_verified_at' => ! empty($googleAuth) ? now() : null,
                'terms_acknowledged_at' => now(),
                'privacy_acknowledged_at' => now(),
            ]);

            session()->forget('google_auth');

            Student::create([
                'account_id' => $account->id,
                'school_id_number' => trim($input['student_id_number']),
                'first_name' => trim($input['first_name']),
                'middle_name' => $input['middle_name'] ? trim($input['middle_name']) : null,
                'last_name' => trim($input['last_name']),
                'contact_num' => $input['contact_num'] ? trim($input['contact_num']) : null,
                'contact_verification_required' => true,
                'library_status_id' => 1, // Active
                'program' => trim($input['program']),
                'year_level' => trim($input['year_level']),
            ]);

            event(new Registered($account));

            return $account;
        }), 'account.register');
    }
}
