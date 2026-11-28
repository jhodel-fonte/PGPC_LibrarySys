<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Account;

class ExampleTest extends TestCase
{
    use RefreshDatabase;
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }
    
    public function test_users_can_login_as_student(): void
    {
        $user = Account::factory()->create();
        $user->student()->create(['school_id_number' => 'EXAMPLE-'.$user->id, 'first_name' => 'Test', 'last_name' => 'Student', 'library_status_id' => 1]);
        $response = $this->actingAs($user)->get(route('student.profile'));
        $response->assertStatus(200);
    }
    
}
