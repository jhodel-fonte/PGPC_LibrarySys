<?php

namespace Tests\Feature\Auth;

use App\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get(route('login'));

        $response
            ->assertOk()
            ->assertSeeLivewire(\App\Livewire\Pages\Auth\StudentLogin::class);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = Account::factory()->create();

        $component = \Livewire\Livewire::test(\App\Livewire\Pages\Auth\StudentLogin::class)->set('form.turnstileToken', 'testing-token')
            ->set('form.email', $user->email)
            ->set('form.password', 'password');

        $component->call('login');

        $component
            ->assertHasNoErrors()
            ->assertRedirect(route('student.dashboard'));

        $this->assertAuthenticated();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = Account::factory()->create();

        $component = \Livewire\Livewire::test(\App\Livewire\Pages\Auth\StudentLogin::class)->set('form.turnstileToken', 'testing-token')
            ->set('form.email', $user->email)
            ->set('form.password', 'wrong-password');

        $component->call('login');

        $component
            ->assertHasErrors()
            ->assertNoRedirect();

        $this->assertGuest();
    }

    public function test_navigation_menu_can_be_rendered(): void
    {
        $user = Account::factory()->create();

        $user->student()->create(['school_id_number' => 'AUTH-'.$user->id, 'first_name' => 'Test', 'last_name' => 'Student', 'library_status_id' => 1]);
        $this->actingAs($user);

        $response = $this->get(route('student.profile'));

        $response
            ->assertOk()
            ->assertSeeLivewire(\App\Livewire\Pages\Dashboard\StudentDetail::class);
    }

    public function test_users_can_logout(): void
    {
        $user = Account::factory()->create();

        $this->actingAs($user);

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertGuest();
    }
}
