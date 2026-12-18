<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Student;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AccountSecurity
{
    private function locked(Account $actor): Account
    {
        abort_if($actor->isDeactivated(), 403);
        // Match account lifecycle's student-before-account coordination.
        Student::where('account_id', $actor->id)->orderBy('id')->lockForUpdate()->get();
        $current = Account::lockForUpdate()->findOrFail($actor->id);
        abort_if($current->isDeactivated(), 403);

        return $current;
    }

    public function changePassword(Account $actor, array $input, bool $setup = false): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Password changed', function () use ($actor, $input, $setup) {
            $user = $this->locked($actor);
            if ($setup) {
                abort_unless($user->isStudent() && ! $user->setup_email_required && $user->setup_password_prompt, 403);
            }
            Validator::make($input, [
                'current_password' => $setup ? 'nullable' : 'required|string',
                'password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
            ])->validate();
            if (! $setup && (! Hash::check($input['current_password'], $user->password_hash) || $input['current_password'] === $input['password'])) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect or the new password is unchanged.']);
            }
            $user->forceFill(['password_hash' => Hash::make($input['password']), 'password_changed_at' => now(), 'password_change_reminder' => false, 'setup_password_prompt' => false])->save();
            AuditTrail::businessEvent('account.password_changed', $user);
        }), 'account.password.change');
    }

    public function setupEmail(Account $actor, string $email): Account
    {
        return AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Setup email changed', function () use ($actor, $email) {
            $user = $this->locked($actor);
            abort_unless($user->isStudent() && $user->setup_email_required, 403);
            $email = mb_strtolower(trim($email));
            Validator::make(compact('email'), ['email' => 'required|email:rfc|max:255'])->validate();
            if (Account::withTrashed()->where('id', '!=', $user->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'This email address is already in use.']);
            }
            $user->forceFill(['email' => $email, 'is_email_verified' => false, 'email_verified_at' => null])->save();

            return $user;
        }), 'account.setup.email');
    }

    public function skipSetupPassword(Account $actor): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Password setup deferred', function () use ($actor) {
            $user = $this->locked($actor);
            abort_unless($user->isStudent() && ! $user->setup_email_required && $user->setup_password_prompt, 403);
            $user->forceFill(['setup_password_prompt' => false])->save();
        }), 'account.setup.defer');
    }

    public function verifyContact(Account $actor, string $channel, string $code): Account
    {
        return AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Contact verified', function () use ($actor, $channel, $code) {
            $user = $this->locked($actor);
            abort_unless($user->student && ($user->student->contact_verification_required || $channel === 'sms'), 403);
            Validator::make(compact('channel', 'code'), ['channel' => 'required|in:email,sms', 'code' => ['required', 'regex:/^\d{6}$/']])->validate();
            $destination = $channel === 'email' ? $user->email : $user->student->contact_num;
            if (! app(ContactOtp::class)->verify('registration', $user->id, $channel, $destination, $code)) {
                throw ValidationException::withMessages([($channel === 'email' ? 'emailCode' : 'smsCode') => 'Invalid or expired code. Please try again.']);
            }
            if ($channel === 'email') {
                $user->forceFill(['is_email_verified' => true, 'email_verified_at' => now()])->save();
            } else {
                $user->student->forceFill(['phone_verified_at' => now()])->save();
            }
            if ($user->is_email_verified && $user->student->phone_verified_at && $user->student->contact_verification_required) {
                $user->student->forceFill(['contact_verification_required' => false])->save();
            }

            return $user->fresh('student');
        }), 'account.contact.verify');
    }

    public function current(Account $actor): Account
    {
        abort_if($actor->isDeactivated(), 403);

        return $actor->fresh('student');
    }
}
