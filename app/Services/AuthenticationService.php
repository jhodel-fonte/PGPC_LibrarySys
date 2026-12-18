<?php

namespace App\Services;

use App\Exceptions\AccountDeactivatedException;
use App\Models\Account;
use App\Models\Librarian;
use App\Models\Student;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthenticationService
{
    public function authenticate(array $input, array $allowedRoles = []): Account
    {
        $input = array_replace(['remember' => false, 'turnstileToken' => null], $input);
        Validator::make($input, [
            'email' => 'required|string|max:255', 'password' => 'required|string', 'remember' => 'boolean',
            'turnstileToken' => app()->environment('testing') ? 'nullable|string' : 'required|string',
        ])->validate();

        $this->ensureIsNotRateLimited($input['email']);

        if (! TurnstileService::verify($input['turnstileToken'], 'login', request()->ip())) {
            AuditTrail::failedSignIn($input['email'], 'verification_failed');
            throw ValidationException::withMessages([
                'form.turnstileToken' => 'Security verification failed. Please check the box again.',
            ]);
        }

        $loginInput = trim($input['email']);
        $isEmail = filter_var($loginInput, FILTER_VALIDATE_EMAIL);

        // 1. Locate the user account by email, username, or school ID scoped to allowed roles (including soft-deleted accounts)
        $accountQuery = Account::withTrashed()->with('role', 'status');
        if (! empty($allowedRoles)) {
            $accountQuery->whereHas('role', function ($q) use ($allowedRoles) {
                $q->whereIn('name', $allowedRoles);
            });
        }

        $account = null;

        if ($isEmail) {
            $account = (clone $accountQuery)->where('email', $loginInput)->first();
        } else {
            // Try username
            $account = (clone $accountQuery)->where('username', $loginInput)->first();

            // Try librarian school ID (only if staff roles are allowed)
            if (! $account && (empty($allowedRoles) || array_intersect(['Admin', 'Head Librarian', 'Librarian'], $allowedRoles))) {
                $librarian = Librarian::withTrashed()->where('school_id_number', $loginInput)->first();
                if ($librarian && $librarian->account_id) {
                    $account = (clone $accountQuery)->where('id', $librarian->account_id)->first();
                }
            }

            // Try student school ID (only if student role is allowed)
            if (! $account && (empty($allowedRoles) || in_array('Student', $allowedRoles))) {
                $student = Student::withTrashed()->where('school_id_number', $loginInput)->first();
                if ($student && $student->account_id) {
                    $account = (clone $accountQuery)->where('id', $student->account_id)->first();
                }
            }
        }

        // 2. Validate existence and password
        if (! $account || ! Hash::check($input['password'], $account->getAuthPassword())) {
            AuditTrail::failedSignIn($loginInput);
            RateLimiter::hit($this->throttleKey($input['email']));

            if ($account) {
                $account->increment('failed_attempts');
            }

            throw ValidationException::withMessages([
                'form.email' => 'Invalid username or password.',
            ]);
        }

        // 3. Fallback role access safeguard
        if (! empty($allowedRoles)) {
            $userRole = $account->role?->name;
            if (! in_array($userRole, $allowedRoles)) {
                AuditTrail::failedSignIn($loginInput, 'role_unavailable');
                RateLimiter::hit($this->throttleKey($input['email']));

                throw ValidationException::withMessages([
                    'form.email' => 'Invalid username or password. Please try again.',
                ]);
            }
        }

        // 4. Verify account status and soft-delete state (Account Deactivated Check)
        $isDeactivated = $account->trashed()
            || ($account->status && in_array(strtolower($account->status->status_name), ['inactive', 'disabled', 'suspended', 'deactivated']))
            || ($account->student()->withTrashed()->whereNotNull('deleted_at')->exists())
            || ($account->librarian()->withTrashed()->whereNotNull('deleted_at')->exists());

        if ($isDeactivated) {
            AuditTrail::failedSignIn($loginInput, 'account_unavailable');
            RateLimiter::hit($this->throttleKey($input['email']));

            throw new AccountDeactivatedException;
        }

        // 5. Update login stats on success
        $account->update([
            'last_login' => now(),
            'failed_attempts' => 0,
        ]);

        Auth::login($account, $input['remember']);
        session()->put('password_reminder_account', $account->password_change_reminder ? $account->id : null);

        RateLimiter::clear($this->throttleKey($input['email']));

        return $account;
    }

    protected function ensureIsNotRateLimited(string $identifier): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($identifier), 5)) {
            return;
        }

        event(new Lockout(request()));
        AuditTrail::failedSignIn($identifier, 'rate_limited');

        $seconds = RateLimiter::availableIn($this->throttleKey($identifier));

        throw ValidationException::withMessages([
            'form.email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    protected function throttleKey(string $identifier): string
    {
        return Str::transliterate(Str::lower(trim($identifier)).'|'.request()->ip());
    }
}
