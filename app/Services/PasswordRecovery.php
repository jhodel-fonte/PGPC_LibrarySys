<?php

namespace App\Services;

use App\Mail\ResetEmail;
use App\Models\Account;
use App\Models\Student;
use App\Support\EmailUrl;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordRecovery
{
    public function accountFor(string $identifier): ?Account
    {
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return Account::where('email', Str::lower($identifier))->first();
        }
        $phone = app(SmsService::class)->formatPhoneNumber($identifier);
        if (! $phone) {
            return null;
        }
        $matched = null;
        foreach (Student::whereNotNull('phone_verified_at')->whereNotNull('contact_num')->cursor() as $student) {
            if (app(SmsService::class)->formatPhoneNumber($student->contact_num) !== $phone) {
                continue;
            }
            if ($matched !== null) {
                return null;
            }
            $matched = $student;
        }

        return $matched?->account;
    }

    public function request(string $identifierInput, string $channelInput, string $ip, string $sessionHash): array
    {
        Validator::make(['email' => $identifierInput, 'channel' => $channelInput], ['email' => 'required|string|max:255', 'channel' => 'required|in:email,sms'])->validate();
        $identifier = trim($identifierInput);
        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
        $phone = $isEmail ? '' : app(SmsService::class)->formatPhoneNumber($identifier);
        if (! $isEmail && ! $phone) {
            throw ValidationException::withMessages(['email' => 'Enter a valid email address or Philippine mobile number.']);
        }
        $identifier = $isEmail ? Str::lower($identifier) : $phone;
        $channel = $isEmail ? $channelInput : 'sms';
        $key = 'recovery-request:'.hash('sha256', $identifier).'|'.$ip;
        $ipKey = 'recovery-ip:'.$ip;
        $smsCooldownKey = 'recovery-sms-cooldown:'.hash('sha256', $identifier);
        $emailCooldownKey = 'recovery-email-cooldown:'.hash('sha256', $identifier);
        if ($channel === 'sms' && RateLimiter::tooManyAttempts($smsCooldownKey, 1)) {
            throw ValidationException::withMessages(['email' => 'Please wait '.RateLimiter::availableIn($smsCooldownKey).' seconds before requesting another SMS.']);
        }
        if ($channel === 'email' && RateLimiter::tooManyAttempts($emailCooldownKey, 1)) {
            throw ValidationException::withMessages(['email' => 'Please wait '.RateLimiter::availableIn($emailCooldownKey).' seconds before requesting another email.']);
        }
        if (RateLimiter::tooManyAttempts($key, 3) || RateLimiter::tooManyAttempts($ipKey, 10)) {
            throw ValidationException::withMessages(['email' => 'Too many requests. Please wait before trying again.']);
        }
        RateLimiter::hit($key, 600);
        RateLimiter::hit($ipKey, 600);
        if ($channel === 'sms') {
            RateLimiter::hit($smsCooldownKey, 120);
        }
        if ($channel === 'email') {
            RateLimiter::hit($emailCooldownKey, max(1, (int) config('auth.passwords.'.config('auth.defaults.passwords', 'users').'.throttle', 60)));
        }
        $user = $this->accountFor($identifier);
        if ($user) {
            app(ContactOtp::class)->revokeRecoveryAuthorization($user->id, $sessionHash);
        }
        try {
            if ($user && $channel === 'email' && $isEmail) {
                Cache::lock('recovery-reset:'.$user->id, 60)->block(5, function () use ($user) {
                    $status = DB::transaction(function () use ($user) {
                        if (! $user->isStudent()) {
                            return Password::sendResetLink(['email' => $user->email]);
                        }

                        return Password::sendResetLink(['email' => $user->email], function ($account, $token) {
                            $url = EmailUrl::route('password.reset', ['token' => $token, 'email' => $account->email]);
                            app(ContactOtp::class)->send('recovery', $account->id, 'email', $account->email, function ($code, $expiresAt) use ($account, $url) {
                                Mail::to($account->email)->sendNow(new ResetEmail($url, $account, $code, $expiresAt));
                            });
                        });
                    });
                    if ($user->isStudent() && $status === Password::RESET_LINK_SENT) {
                        event(new PasswordResetLinkSent($user));
                    }
                });
            } elseif ($user?->isStudent() && $channel === 'sms' && $user->student?->phone_verified_at && $user->student->contact_num) {
                Cache::lock('recovery-reset:'.$user->id, 60)->block(5, fn () => app(ContactOtp::class)->send('recovery', $user->id, 'sms', $user->student->contact_num));
            }
        } catch (\Throwable $e) {
            Log::warning('Password recovery delivery failed.');
        }

        return ['identifier' => $identifier, 'channel' => $channel];
    }

    public function verify(string $identifier, string $channel, string $code, string $sessionHash): ?string
    {
        Validator::make(compact('channel', 'code'), ['channel' => 'required|in:email,sms', 'code' => ['required', 'regex:/^\d{6}$/']])->validate();
        $authorization = null;
        $user = $this->accountFor($identifier);
        $valid = $user?->isStudent() && Cache::lock('recovery-reset:'.$user->id, 60)->block(5, function () use ($user, $channel, $code, $sessionHash, &$authorization) {
            $user = Account::find($user->id);
            $destination = $channel === 'email' ? $user?->email : $user?->student?->contact_num;
            if (! $user?->isStudent() || ! $destination || ($channel === 'sms' && ! $user->student?->phone_verified_at)
                || ! app(ContactOtp::class)->verify('recovery', $user->id, $channel, $destination, $code)) {
                return false;
            }
            $authorization = Str::random(64);
            Cache::put('recovery-authorization:'.$user->id, [
                'token' => hash('sha256', $authorization),
                'session' => $sessionHash,
                'password' => hash_hmac('sha256', (string) $user->password_hash, config('app.key')),
                'destination' => hash_hmac('sha256', $destination, config('app.key')),
                'channel' => $channel,
            ], now()->addMinutes(10));

            return true;
        });

        if (! $valid) {
            AuditTrail::security('account.recovery_verify', 'denied', null, ['reason' => 'invalid_recovery', 'identifier_hash' => hash_hmac('sha256', mb_strtolower(trim($identifier)), (string) config('app.key'))]);
        }

        return $valid ? $authorization : null;
    }

    public function reset(string $identifier, string $channel, string $authorization, string $sessionHash, string $password, string $password_confirmation): bool
    {
        Validator::make(compact('channel', 'password', 'password_confirmation'), ['channel' => 'required|in:email,sms', 'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/[A-Z]/', 'regex:/[0-9]/']])->validate();
        $user = $this->accountFor($identifier);
        if (! $user?->isStudent()) {
            return false;
        }
        $reset = Cache::lock('recovery-reset:'.$user->id, 60)->block(5, function () use ($user, $channel, $authorization, $sessionHash, $password) {
            $reset = AuditTrail::forActor($user, fn () => AuditTrail::transaction('Password recovered', function () use ($user, $channel, $authorization, $sessionHash, $password) {
                Student::where('account_id', $user->id)->orderBy('id')->lockForUpdate()->get();
                $account = Account::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $auth = Cache::get('recovery-authorization:'.$account->id);
                $destination = $channel === 'email' ? $account->email : $account->student?->contact_num;
                if (! is_array($auth) || ! $destination || ($channel === 'sms' && ! $account->student?->phone_verified_at)
                    || $auth['channel'] !== $channel
                    || ! hash_equals($auth['token'], hash('sha256', $authorization))
                    || ! hash_equals($auth['session'], $sessionHash)
                    || ! hash_equals($auth['password'], hash_hmac('sha256', (string) $account->password_hash, config('app.key')))
                    || ! hash_equals($auth['destination'], hash_hmac('sha256', $destination, config('app.key')))) {
                    return false;
                }
                $values = ['password_hash' => Hash::make($password), 'remember_token' => Str::random(60), 'password_changed_at' => now(), 'password_change_reminder' => false, 'setup_password_prompt' => false];
                if ($channel === 'email') {
                    $values += ['is_email_verified' => true, 'email_verified_at' => $account->email_verified_at ?? now()];
                }
                $account->forceFill($values)->save();
                Password::broker()->deleteToken($account);
                event(new PasswordReset($account));
                AuditTrail::businessEvent('account.password_recovered', $account);

                return true;
            }));
            if ($reset) {
                app(ContactOtp::class)->clearRecovery($user->id);
            }

            return $reset;
        });

        return $reset;
    }
}
