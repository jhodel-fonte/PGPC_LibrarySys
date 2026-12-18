<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountManagement
{
    public function authorize(?Account $actor, Account $target, string $action = 'view', bool $allowSelf = false): void
    {
        abort_unless($actor && ! $actor->isDeactivated(), 403);
        if ($action === 'view' && ($target->trashed() || $target->student()->withTrashed()->whereNotNull('deleted_at')->exists()
            || $target->librarian()->withTrashed()->whereNotNull('deleted_at')->exists())) {
            abort_unless($actor->isAdmin(), 403);
        }
        if ($allowSelf && (int) $actor->id === (int) $target->id) {
            return;
        }
        if ($target->isAdmin()) {
            abort_unless($actor->isAdmin(), 403);

            return;
        }
        $student = $target->isStudent();
        $allowed = match ($action) {
            'view' => $student ? EmployeeRoleService::canViewStudents($actor) : EmployeeRoleService::canViewLibrarians($actor),
            'delete' => $student ? EmployeeRoleService::canDeleteStudent($actor) : EmployeeRoleService::canManageLibrarians($actor),
            'restore' => $student ? (EmployeeRoleService::canEditStudent($actor) || EmployeeRoleService::canDeleteStudent($actor)) : EmployeeRoleService::canManageLibrarians($actor),
            default => $student ? EmployeeRoleService::canEditStudent($actor) : EmployeeRoleService::canManageLibrarians($actor),
        };
        abort_unless($allowed, 403);
    }

    public function updateProfile(?Account $actor, int $id, array $input, bool $administration = false): void
    {
        try {
            AuditTrail::forActor($actor, fn () => $this->performUpdateProfile($actor, $id, $input, $administration), 'AccountManagement.updateProfile');
        } catch (QueryException $exception) {
            DatabaseConflicts::rethrow($exception, ['email' => 'email', 'school_id_number' => 'school_id_number']);
        }
    }

    private function performUpdateProfile(?Account $actor, int $id, array $input, bool $administration = false): void
    {
        $target = Account::findOrFail($id);
        $this->authorize($actor, $target, 'edit', ! $administration);
        $profile = $target->student ?? $target->librarian;
        abort_unless($profile, 404);
        foreach (['middle_name', 'contact_num', 'gender', 'program', 'year_level', 'note', 'date_of_birth', 'enrollment_status', 'enrollment_year', 'image_url'] as $field) {
            if (array_key_exists($field, $input) && $input[$field] === '') {
                $input[$field] = null;
            }
        }
        $data = Validator::make($input, [
            'first_name' => 'required|string|max:100', 'last_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('accounts', 'email')->ignore($id)],
            'contact_num' => 'nullable|string|max:20', 'gender' => 'nullable|in:Male,Female',
            'program' => 'nullable|string|max:255', 'year_level' => 'nullable|string|max:50',
            'note' => 'nullable|string|max:3000',
            'school_id_number' => ['sometimes', 'required', 'string', 'max:50', Rule::unique($target->student ? 'students' : 'librarians', 'school_id_number')->ignore($profile->id)],
            'date_of_birth' => ['nullable', 'regex:/^(0[1-9]|1[0-2])-\d{4}$/'],
            'enrollment_status' => 'nullable|in:Regular,Irregular,Transferee,Returnee',
            'enrollment_year' => 'nullable|integer|min:2000|max:'.(now()->year + 1),
            'library_status_id' => 'sometimes|required|integer|exists:library_statuses,id',
            'image_url' => 'nullable|string|max:255',
            'role' => 'sometimes|required|in:Librarian,Head Librarian',
            'permissions' => 'sometimes|array', 'permissions.*' => 'boolean',
        ])->validate();
        AuditTrail::transaction('Account profile updated', function () use ($actor, $id, $data, $administration) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'edit', ! $administration);
            $profile = $target->student ?? $target->librarian;
            abort_unless($profile, 404);
            $fields = $target->student
                ? ['first_name', 'middle_name', 'last_name', 'contact_num', 'gender', 'program', 'year_level', 'note']
                : ['first_name', 'middle_name', 'last_name', 'contact_num', 'gender'];
            if ($administration) {
                $fields = array_merge($fields, $target->student
                    ? ['school_id_number', 'date_of_birth', 'enrollment_status', 'enrollment_year', 'library_status_id', 'image_url']
                    : ['school_id_number', 'image_url']);
            }
            $profile->update(Arr::only($data, $fields));
            $email = mb_strtolower(trim($data['email']));
            $changed = $email !== mb_strtolower((string) $target->email);
            $changes = ['email' => $email] + ($changed ? ['is_email_verified' => false, 'email_verified_at' => null] : []);
            if ($administration && ! $target->student && isset($data['role'])) {
                $changes['role_id'] = Role::where('name', $data['role'])->firstOrFail()->id;
            }
            $target->update($changes);
            if ($administration && ! $target->student && isset($data['permissions'])) {
                $ids = Permission::whereIn('name', array_keys($data['permissions']))->pluck('id', 'name');
                if (count($ids) !== count($data['permissions'])) {
                    throw ValidationException::withMessages(['permissions' => 'Unknown account permission.']);
                }
                $permissions = [];
                foreach ($data['permissions'] as $name => $allowed) {
                    $permissions[$ids[$name]] = ['is_allowed' => (bool) $allowed];
                }
                AuditTrail::syncRelationship($target, 'permissions', $permissions);
            }
        });
    }

    public function setStatus(?Account $actor, int $id, int $statusId): Account
    {
        return AuditTrail::forActor($actor, fn () => $this->performSetStatus($actor, $id, $statusId), 'AccountManagement.setStatus');
    }

    private function performSetStatus(?Account $actor, int $id, int $statusId): Account
    {
        return AuditTrail::transaction('Account status updated', function () use ($actor, $id, $statusId) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'edit');
            Validator::make(['selectedStatusId' => $statusId], ['selectedStatusId' => 'required|integer|exists:account_statuses,id'])->validate();
            $target->update(['status_id' => $statusId]);

            return $target;
        });
    }

    public function setReservationBlock(?Account $actor, int $id, bool $blocked): void
    {
        AuditTrail::forActor($actor, fn () => $this->performSetReservationBlock($actor, $id, $blocked), 'AccountManagement.setReservationBlock');
    }

    private function performSetReservationBlock(?Account $actor, int $id, bool $blocked): void
    {
        AuditTrail::transaction('Reservation access changed', function () use ($actor, $id, $blocked) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'edit');
            abort_unless($target->isStudent(), 422);
            $target->update(['reservations_blocked' => $blocked]);
        });
    }

    public function toggleEmailVerification(?Account $actor, int $id): Account
    {
        return AuditTrail::forActor($actor, fn () => $this->performToggleEmailVerification($actor, $id), 'AccountManagement.toggleEmailVerification');
    }

    private function performToggleEmailVerification(?Account $actor, int $id): Account
    {
        return AuditTrail::transaction('Email verification changed', function () use ($actor, $id) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'edit');
            $verified = ! $target->is_email_verified;
            $target->update(['is_email_verified' => $verified, 'email_verified_at' => $verified ? now() : null]);

            return $target;
        });
    }

    public function sendPasswordReset(?Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, fn () => $this->performSendPasswordReset($actor, $id), 'AccountManagement.sendPasswordReset');
    }

    private function performSendPasswordReset(?Account $actor, int $id): void
    {
        $target = Account::findOrFail($id);
        $this->authorize($actor, $target, 'edit', true);
        abort_unless($target->email, 422, 'This account has no email address.');
        $target->sendPasswordResetNotification(app('auth.password.broker')->createToken($target));
    }

    public function delete(?Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, fn () => $this->performDelete($actor, $id), 'AccountManagement.delete');
    }

    private function performDelete(?Account $actor, int $id): void
    {
        AuditTrail::transaction('Account deleted', function () use ($actor, $id) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'delete');
            abort_if((int) $actor->id === $id, 403, 'You cannot delete your own account.');
            if ($target->student?->borrowingTransactions()->whereNull('return_date')->whereNull('lost_at')->exists()) {
                throw new \DomainException('Return all active loans before deleting this account.');
            }
            $inactive = AccountStatus::where('status_name', 'Inactive')->value('id');
            if ($inactive) {
                $target->update(['status_id' => $inactive]);
            }
            $target->student?->delete();
            $target->librarian?->delete();
            $target->delete();
        });
    }

    public function restore(?Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, fn () => $this->performRestore($actor, $id), 'AccountManagement.restore');
    }

    private function performRestore(?Account $actor, int $id): void
    {
        AuditTrail::transaction('Account restored', function () use ($actor, $id) {
            $target = $this->locked($id);
            $this->authorize($actor, $target, 'restore');
            $target->restore();
            $target->student?->restore();
            $target->librarian?->restore();
            $active = AccountStatus::where('status_name', 'Active')->value('id');
            if ($active) {
                $target->update(['status_id' => $active]);
            }
        });
    }

    private function locked(int $id): Account
    {
        // Coordinate account lifecycle changes with checkout's student lock.
        Student::withTrashed()->where('account_id', $id)->lockForUpdate()->first();

        return Account::withTrashed()->with(['student' => fn ($q) => $q->withTrashed(), 'librarian' => fn ($q) => $q->withTrashed()])
            ->lockForUpdate()->findOrFail($id);
    }
}
