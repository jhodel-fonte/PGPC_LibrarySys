<?php

namespace App\Livewire\Pages\Auth;

use App\Models\Account;
use App\Services\ContactOtp;
use App\Services\PasswordRecovery;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('components.layouts.app')]
class ForgotPassword extends Component
{
    public string $email = '';

    public string $channel = 'email';

    public string $code = '';

    public string $password = '';

    public string $password_confirmation = '';

    #[Locked]
    public bool $sent = false;

    #[Locked]
    public string $sentEmail = '';

    #[Locked]
    public string $sentChannel = '';

    #[Locked]
    public bool $verified = false;

    #[Locked]
    public string $authorization = '';

    private function accountFor(string $identifier): ?Account
    {
        return app(PasswordRecovery::class)->accountFor($identifier);
    }

    public function sendPasswordResetLink(): void
    {
        $result = app(PasswordRecovery::class)->request($this->email, $this->channel, (string) request()->ip(), hash('sha256', session()->getId()));
        $this->reset('verified', 'authorization', 'code', 'password', 'password_confirmation');
        $this->sentEmail = $result['identifier'];
        $this->sentChannel = $result['channel'];
        $this->sent = true;
    }

    public function resend(): void
    {
        abort_unless($this->sent, 403);
        $this->email = $this->sentEmail;
        $this->channel = $this->sentChannel;
        $this->resetErrorBag();
        $this->sendPasswordResetLink();
    }

    public function verifyCode(): void
    {
        abort_unless($this->sent && in_array($this->sentChannel, ['email', 'sms'], true), 403);
        $authorization = app(PasswordRecovery::class)->verify($this->sentEmail, $this->sentChannel, $this->code, hash('sha256', session()->getId()));
        if (! $authorization) {
            $this->addError('code', 'Invalid or expired code, or too many attempts. Please wait and try again.');

            return;
        }
        $this->authorization = $authorization;
        $this->code = '';
        $this->verified = true;
    }

    public function resetWithCode(): void
    {
        abort_unless($this->sent && $this->verified && $this->authorization !== '', 403);
        $reset = app(PasswordRecovery::class)->reset($this->sentEmail, $this->sentChannel, $this->authorization, hash('sha256', session()->getId()), $this->password, $this->password_confirmation);
        if (! $reset) {
            $this->reset('verified', 'authorization');
            $this->addError('code', 'Your recovery session has expired. Request a new code.');

            return;
        }
        $this->reset('authorization', 'password', 'password_confirmation');
        session()->flash('status', 'Your password has been reset.');
        $this->redirectRoute('login', navigate: false);
    }

    public function useDifferentEmail(): void
    {
        if ($this->sent && ($user = $this->accountFor($this->sentEmail))) {
            app(ContactOtp::class)->revokeRecoveryAuthorization($user->id, hash('sha256', session()->getId()));
        }
        $this->reset('sent', 'sentEmail', 'sentChannel', 'verified', 'authorization', 'code', 'password', 'password_confirmation');
        $this->resetErrorBag();
    }

    public function render()
    {
        return view('livewire.pages.auth.forgot-password');
    }
}
