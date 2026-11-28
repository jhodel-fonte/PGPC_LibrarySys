<?php

namespace Tests\Feature\Auth;

use App\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_can_be_updated(): void
    {
        $user = Account::factory()->create();

        $this->actingAs($user);

        $component = \Livewire\Livewire::test(\App\Livewire\Components\ChangePassword::class)
            ->set('current_password', 'password')
            ->set('password', 'New-password123')
            ->set('password_confirmation', 'New-password123')
            ->call('save');

        $component
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertTrue(Hash::check('New-password123', $user->refresh()->password_hash));
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = Account::factory()->create();

        $this->actingAs($user);

        $component = \Livewire\Livewire::test(\App\Livewire\Components\ChangePassword::class)
            ->set('current_password', 'wrong-password')
            ->set('password', 'New-password123')
            ->set('password_confirmation', 'New-password123')
            ->call('save');

        $component
            ->assertHasErrors(['current_password'])
            ->assertNoRedirect();
    }
}
