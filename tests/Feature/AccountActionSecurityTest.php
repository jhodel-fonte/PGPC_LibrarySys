<?php

namespace Tests\Feature;

use App\Livewire\Pages\Dashboard\StudentDetail;
use App\Models\Account;
use App\Models\Student;
use App\Services\AccountManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccountActionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function student(): Account
    {
        $account = Account::factory()->create(['role_id' => 4]);
        Student::create(['account_id' => $account->id, 'school_id_number' => 'SEC-'.$account->id,
            'first_name' => 'Test', 'last_name' => 'Student', 'library_status_id' => 1]);
        return $account;
    }

    public function test_student_cannot_change_own_status_or_another_profile(): void
    {
        $actor = $this->student();
        $other = $this->student();
        $this->actingAs($actor);
        Livewire::test(StudentDetail::class, ['userId' => $actor->id, 'isProfile' => true])
            ->set('selectedStatusId', 1)->call('updateStatus')->assertForbidden();
        try {
            app(AccountManagement::class)->updateProfile($actor, $other->id, []);
            $this->fail('Another profile must not be writable.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($other->email, $other->fresh()->email);
    }

    public function test_profile_updates_are_atomic(): void
    {
        $actor = $this->student();
        $this->actingAs($actor);
        $service = app(AccountManagement::class);
        $input = ['first_name' => 'Changed', 'last_name' => 'Student', 'email' => 'changed@example.test'];
        Account::updating(function ($account) use ($actor) {
            if ($account->id === $actor->id && $account->email === 'changed@example.test') throw new \RuntimeException('Injected failure');
        });
        try {
            $service->updateProfile($actor, $actor->id, $input);
            $this->fail('The injected failure must abort the update.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Test', $actor->fresh()->student->first_name);
            $this->assertSame($actor->email, $actor->fresh()->email);
        }
    }

    public function test_changed_email_loses_verification_and_preserves_unsubmitted_profile_fields(): void
    {
        $actor = $this->student();
        $actor->student->update(['program' => 'BSIT']);
        $this->actingAs($actor);
        app(AccountManagement::class)->updateProfile($actor, $actor->id, [
            'first_name' => 'Changed', 'last_name' => 'Student', 'email' => 'new@example.test',
        ]);
        $fresh = $actor->fresh();
        $this->assertFalse($fresh->is_email_verified);
        $this->assertNull($fresh->email_verified_at);
        $this->assertSame('BSIT', $fresh->student->program);
    }

    public function test_status_only_deactivation_revokes_an_existing_session(): void
    {
        $admin = Account::factory()->create(['role_id' => 1]);
        $this->actingAs($admin);
        $admin->update(['status_id' => 2]);
        $this->get('/admin/dashboard')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_http_test_messaging_endpoints_are_removed(): void
    {
        foreach (['send-test-email', 'send-test-sms', 'send-test-alert'] as $path) {
            $this->get('/'.$path)->assertNotFound();
        }
    }

    public function test_student_cannot_load_staff_or_general_details_for_another_account(): void
    {
        $actor = $this->student();
        $staff = Account::whereHas('librarian')->firstOrFail();
        Livewire::actingAs($actor)->test(\App\Livewire\Components\Usermanager\LibrarianDetail::class,
            ['userId' => $staff->id])->assertForbidden();
        Livewire::actingAs($actor)->test(\App\Livewire\Pages\Dashboard\UserDetails::class,
            ['id' => $staff->encrypted_id])->assertForbidden();
    }

    public function test_view_only_staff_cannot_write_and_revoked_view_is_rechecked(): void
    {
        $target = $this->student();
        $staff = Account::factory()->create(['role_id' => \App\Models\Role::where('name', 'Librarian')->value('id')]);
        $permissions = \App\Models\Permission::all()->mapWithKeys(fn ($permission) => [$permission->id => ['is_allowed' => $permission->name === 'view_students']])->all();
        $staff->permissions()->sync($permissions);
        Livewire::actingAs($staff)->test(StudentDetail::class, ['userId' => $target->id])
            ->call('updateStatus')->assertForbidden();
        $staff->permissions()->updateExistingPivot(\App\Models\Permission::where('name', 'view_students')->value('id'), ['is_allowed' => false]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Queries\AccountProfiles::class)->student($staff->fresh(), $target->id);
    }
}
