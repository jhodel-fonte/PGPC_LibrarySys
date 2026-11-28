<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response
            ->assertOk()
            ->assertSeeVolt('pages.auth.register');
    }

    public function test_new_users_can_register(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->mock(\App\Services\SmsService::class, function ($mock) {
            $mock->shouldReceive('formatPhoneNumber')->andReturn('639171234567');
            $mock->shouldReceive('sendOtp')->andReturn(true);
        });
        $component = Volt::test('pages.auth.register')
            ->set('form.student_id_number', 'REGISTER-001')->set('form.first_name', 'Test')
            ->set('form.last_name', 'Student')->set('form.program', array_key_first(config('settings.college.programs')))
            ->set('form.year_level', '1st Year')->set('form.contact_num', '09171234567')
            ->set('form.username', 'registration_test')->set('form.email', 'registration@example.test')
            ->set('form.password', 'Password123')->set('form.password_confirmation', 'Password123')->set('form.terms', true)
            ->call('register')->assertHasNoErrors()->assertRedirect(route('student.contact.verify'));
        $this->assertDatabaseHas('accounts', ['username' => 'registration_test', 'status_id' => 4, 'is_email_verified' => false]);
        $this->assertAuthenticated();
    }
}
