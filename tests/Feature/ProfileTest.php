<?php

namespace Tests\Feature;

use App\Livewire\Pages\Dashboard\StudentDetail;
use App\Models\Account;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private function student(): Account
    {
        $account = Account::factory()->create(['role_id' => 4]);
        Student::create(['account_id' => $account->id, 'school_id_number' => 'PROFILE-'.$account->id,
            'first_name' => 'Original', 'last_name' => 'Student', 'library_status_id' => 1]);
        return $account;
    }

    public function test_active_student_profile_page_is_displayed(): void
    {
        $account = $this->student();
        $this->actingAs($account)->get(route('student.profile'))->assertOk()->assertSeeLivewire(StudentDetail::class);
    }

    public function test_current_profile_component_updates_own_information(): void
    {
        $account = $this->student();
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $account->id, 'isProfile' => true])
            ->set('editFirstName', 'Updated')->set('editEmail', 'profile-updated@example.test')
            ->call('saveEditModal')->assertHasNoErrors();
        $this->assertSame('Updated', $account->fresh()->student->first_name);
        $this->assertSame('profile-updated@example.test', $account->fresh()->email);
        $this->assertFalse($account->fresh()->is_email_verified);
        $this->assertNull($account->fresh()->email_verified_at);
    }

    public function test_unchanged_email_keeps_its_verification(): void
    {
        $account = $this->student();
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $account->id, 'isProfile' => true])
            ->set('editFirstName', 'Updated')->call('saveEditModal')->assertHasNoErrors();
        $this->assertTrue($account->fresh()->is_email_verified);
        $this->assertNotNull($account->fresh()->email_verified_at);
    }

    public function test_student_cannot_load_another_profile(): void
    {
        $account = $this->student();
        $other = $this->student();
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $other->id])->assertForbidden();
    }

    public function test_profile_target_cannot_be_replaced_from_the_browser(): void
    {
        $account = $this->student();
        $other = $this->student();
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        Livewire::actingAs($account)->test(StudentDetail::class, ['userId' => $account->id, 'isProfile' => true])
            ->set('userId', $other->id);
    }
}
