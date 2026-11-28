<?php

namespace Tests\Feature\Auth;

use App\Mail\ResetEmail;
use App\Models\Account;
use App\Livewire\Pages\Auth\ForgotPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Mail, Password};
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $this->get(route('password.request'))->assertOk()->assertSeeLivewire(ForgotPassword::class);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Mail::fake();
        $user = Account::factory()->create();
        Livewire::test(ForgotPassword::class)->set('email', $user->email)
            ->call('sendPasswordResetLink')->assertHasNoErrors()->assertSet('sent', true);
        Mail::assertSent(ResetEmail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->otp !== null && str_contains($mail->url, 'reset-password/'));
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        $user = Account::factory()->create();
        $token = Password::createToken($user);
        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()->assertSeeVolt('pages.auth.reset-password');
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $user = Account::factory()->create();
        $token = Password::createToken($user);
        Volt::test('pages.auth.reset-password', ['token' => $token])
            ->set('email', $user->email)->set('password', 'New-password123')
            ->set('password_confirmation', 'New-password123')->call('resetPassword')->assertHasNoErrors()->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('New-password123', $user->fresh()->password_hash));
        $this->assertFalse(Password::tokenExists($user, $token));
    }

    public function test_invalid_token_cannot_change_password(): void
    {
        $user = Account::factory()->create();
        Volt::test('pages.auth.reset-password', ['token' => 'invalid'])
            ->set('email', $user->email)->set('password', 'New-password123')
            ->set('password_confirmation', 'New-password123')->call('resetPassword')->assertHasErrors('email');
        $this->assertTrue(Hash::check('password', $user->fresh()->password_hash));
    }
}
