<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\Librarian;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class StaffAccountCreator
{
    public function createStudent(Account $actor, array $values): Student
    {
        return AuditTrail::forActor($actor, function () use ($actor, $values) {
            abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canCreateStudent($actor), 403);
            $defaults = ['contactNum' => '', 'dateOfBirth' => '', 'email' => '', 'enrollmentStatus' => 'Regular', 'enrollmentYear' => '', 'firstName' => '', 'gender' => '', 'lastName' => '', 'libraryStatus' => '1', 'middleName' => '', 'note' => '', 'program' => '', 'schoolIdNumber' => '', 'yearLevel' => '', 'photo' => null];
            $values = array_replace($defaults, array_intersect_key($values, $defaults));
            foreach ($values as $field => $value) {
                if (is_string($value)) {
                    $values[$field] = SanitizeInput::clean($value);
                }
            }
            $validation = app(StaffAccountValidation::class);
            Validator::make($values, $validation->studentCreate($values))->validate();
            $input = (object) $values;
            $images = app(ProfileImages::class);
            $newPhoto = $images->prepare('student', $values['photo']);
            try {
                // 1. Fail loudly if required roles or statuses are not configured
                $roleId = Role::where('name', 'Student')->value('id')
                    ?? throw new \RuntimeException('Student role is not configured in the system.');

                $statusId = AccountStatus::where('status_name', 'Active')->value('id')
                    ?? throw new \RuntimeException('Active account status is not configured in the system.');

                // 2. Generate Account Credentials based on system configuration
                $credentials = UserService::generateCredentials([
                    'school_id_number' => $input->schoolIdNumber,
                    'email' => $input->email,
                    'first_name' => $input->firstName,
                    'last_name' => $input->lastName,
                    'role' => 'student',
                ], role: 'student');

                // Ensure unique username with collision resolution
                $baseUsername = $credentials['username'];
                $username = $baseUsername;
                $counter = 1;
                while (Account::where('username', $username)->exists()) {
                    $username = $baseUsername.$counter;
                    $counter++;
                    if ($counter > 100) {
                        throw new \RuntimeException('Unable to generate unique username.');
                    }
                }

                // 3. Atomically create Account and Student inside DB transaction
                $student = AuditTrail::transaction('Student account created', function () use ($input, $validation, $newPhoto, $roleId, $statusId, $username, $credentials) {
                    $account = Account::create([
                        'role_id' => $roleId,
                        'status_id' => $statusId,
                        'username' => $username,
                        'password_hash' => Hash::make($credentials['password']),
                        'email' => $input->email,
                        'is_email_verified' => true,
                        'email_verified_at' => now(),
                        'password_changed_at' => $credentials['force_change'] ? null : now(),
                        'password_change_reminder' => $credentials['force_change'],
                    ]);

                    return Student::create([
                        'account_id' => $account->id,
                        'school_id_number' => $input->schoolIdNumber,
                        'first_name' => $input->firstName,
                        'middle_name' => $input->middleName ?: null,
                        'last_name' => $input->lastName,
                        'gender' => $input->gender ?: null,
                        'contact_num' => $input->contactNum ?: null,
                        'date_of_birth' => $validation->normalizeBirth($input->dateOfBirth),
                        'image_url' => $newPhoto,
                        'library_status_id' => (int) $input->libraryStatus,
                        'note' => $input->note ?: null,
                        'program' => $input->program,
                        'year_level' => $input->yearLevel,
                        'enrollment_status' => $input->enrollmentStatus ?: 'Regular',
                        'enrollment_year' => $input->enrollmentYear ?: (string) date('Y'),
                    ]);
                });

                return $student;
            } catch (\Throwable $exception) {
                $images->discard($newPhoto);
                DatabaseConflicts::rethrow($exception, ['email' => 'email', 'school_id_number' => 'schoolIdNumber', 'username' => 'schoolIdNumber']);
            }
        }, 'account.student.create');
    }

    public function createLibrarian(Account $actor, array $values): Librarian
    {
        return AuditTrail::forActor($actor, function () use ($actor, $values) {
            abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canManageLibrarians($actor), 403);
            $defaults = ['contactNum' => '', 'email' => '', 'firstName' => '', 'lastName' => '', 'middleName' => '', 'permissions' => [
                // Cataloging
                'view_catalog' => false,
                'create_book' => false,
                'edit_book' => false,
                'delete_book' => false,
                'manage_catalog' => false,

                // Circulation Desk
                'manage_circulation' => false,
                'manage_fines' => false,

                // User Administration
                'view_students' => false,
                'create_students' => false,
                'edit_students' => false,
                'delete_students' => false,
                'manage_users' => false,
                'manage_librarian' => false,

                // System & Reports
                'view_reports' => false,
                'manage_system' => false,
            ], 'role' => '', 'schoolIdNumber' => '', 'photo' => null];
            $values = array_replace($defaults, array_intersect_key($values, $defaults));
            foreach ($values as $field => $value) {
                if (is_string($value)) {
                    $values[$field] = SanitizeInput::clean($value);
                }
            }
            $validation = app(StaffAccountValidation::class);
            Validator::make($values, $validation->librarianCreate($values))->validate();
            $input = (object) $values;
            $images = app(ProfileImages::class);
            $newPhoto = $images->prepare('librarian', $values['photo']);
            try {
                // 1. Resolve role and active status
                $targetRoleName = ($input->role === 'librarian_head' || $input->role === 'head_librarian')
                    ? 'Head Librarian'
                    : 'Librarian';

                $roleId = Role::where('name', $targetRoleName)->value('id')
                    ?? throw new \RuntimeException("{$targetRoleName} role is not configured in the system.");

                $statusId = AccountStatus::where('status_name', 'Active')->value('id')
                    ?? throw new \RuntimeException('Active account status is not configured in the system.');

                // 2. Generate Account Credentials based on system configuration
                $credentials = UserService::generateCredentials([
                    'school_id_number' => $input->schoolIdNumber,
                    'email' => $input->email,
                    'first_name' => $input->firstName,
                    'last_name' => $input->lastName,
                    'role' => $input->role,
                ], role: $input->role ?: 'librarian');

                // Ensure unique username with collision resolution
                $baseUsername = $credentials['username'];
                $username = $baseUsername;
                $counter = 1;
                while (Account::where('username', $username)->exists()) {
                    $username = $baseUsername.$counter;
                    $counter++;
                    if ($counter > 100) {
                        throw new \RuntimeException('Unable to generate unique username.');
                    }
                }

                // 3. Atomically create Account, Librarian and assign permissions in DB transaction
                $librarian = AuditTrail::transaction('Librarian account created', function () use ($input, $newPhoto, $roleId, $statusId, $username, $credentials) {
                    $account = Account::create([
                        'role_id' => $roleId,
                        'status_id' => $statusId,
                        'username' => $username,
                        'password_hash' => Hash::make($credentials['password']),
                        'email' => $input->email,
                        'is_email_verified' => true,
                        'email_verified_at' => now(),
                        'password_changed_at' => $credentials['force_change'] ? null : now(),
                        'password_change_reminder' => $credentials['force_change'],
                    ]);

                    $librarianRecord = Librarian::create([
                        'account_id' => $account->id,
                        'school_id_number' => $input->schoolIdNumber,
                        'first_name' => $input->firstName,
                        'middle_name' => $input->middleName ?: null,
                        'last_name' => $input->lastName,
                        'contact_num' => $input->contactNum ?: null,
                        'image_url' => $newPhoto,
                    ]);

                    // Sync custom account permissions
                    if (! empty($input->permissions)) {
                        $permissionsToSync = $input->permissions;
                        if (array_key_exists('manage_circulation', $permissionsToSync)) {
                            $isCircAllowed = (bool) $permissionsToSync['manage_circulation'];
                            $permissionsToSync['view_circulation'] = $isCircAllowed;
                            $permissionsToSync['borrow_book'] = $isCircAllowed;
                            $permissionsToSync['return_book'] = $isCircAllowed;
                        }

                        $permissionRecords = Permission::whereIn('name', array_keys($permissionsToSync))
                            ->get()
                            ->keyBy('name');

                        $syncData = [];
                        foreach ($permissionsToSync as $permName => $isAllowed) {
                            if (isset($permissionRecords[$permName])) {
                                $syncData[$permissionRecords[$permName]->id] = [
                                    'is_allowed' => (bool) $isAllowed,
                                ];
                            }
                        }

                        if (! empty($syncData)) {
                            $before = $account->permissions()->get()->mapWithKeys(fn ($permission) => [$permission->name => (bool) $permission->pivot->is_allowed])->all();
                            $account->permissions()->sync($syncData);
                            $after = $account->permissions()->get()->mapWithKeys(fn ($permission) => [$permission->name => (bool) $permission->pivot->is_allowed])->all();
                            if ($before != $after) {
                                AuditTrail::record($account, 'permissions_changed', $before, $after);
                            }
                        }
                    }

                    return $librarianRecord;
                });

                return $librarian;
            } catch (\Throwable $exception) {
                $images->discard($newPhoto);
                DatabaseConflicts::rethrow($exception, ['email' => 'email', 'school_id_number' => 'schoolIdNumber', 'username' => 'schoolIdNumber']);
            }
        }, 'account.librarian.create');
    }
}
