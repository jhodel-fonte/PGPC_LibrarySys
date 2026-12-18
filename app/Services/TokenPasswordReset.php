<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TokenPasswordReset
{
    public function reset(array $input): string
    {
        $input = Validator::make($input, ['token' => 'required|string', 'email' => 'required|email|max:255', 'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/[A-Z]/', 'regex:/[0-9]/']])->validate() + ['password_confirmation' => $input['password_confirmation'] ?? ''];
        $reset = fn () => DB::transaction(fn () => Password::reset(
            $input,
            function ($user) use ($input) {
                AuditTrail::forActor($user, function () use ($user, $input) {
                    $user->forceFill([
                        'password_hash' => Hash::make($input['password']),
                        'remember_token' => Str::random(60),
                        'password_changed_at' => now(),
                        'password_change_reminder' => false,
                        'setup_password_prompt' => false,
                        'is_email_verified' => true,
                        'email_verified_at' => $user->email_verified_at ?? now(),
                    ])->save();

                    AuditTrail::businessEvent('account.password_recovered', $user);
                    event(new PasswordReset($user));
                });
            }
        ));

        $account = Account::where('email', $input['email'])->first();
        $status = $account ? Cache::lock('recovery-reset:'.$account->id, 60)->block(5, function () use ($account, $reset) {
            $status = $reset();
            if ($status === Password::PASSWORD_RESET) {
                app(ContactOtp::class)->clearRecovery($account->id);
            }

            return $status;
        }) : $reset();

        if ($status !== Password::PASSWORD_RESET) {
            AuditTrail::security('account.password_recovery', 'denied', null, ['reason' => 'invalid_recovery']);
        }

        return $status;
    }
}
