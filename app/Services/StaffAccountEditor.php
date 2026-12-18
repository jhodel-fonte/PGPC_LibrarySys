<?php

namespace App\Services;

use App\Models\Account;
use App\Queries\AccountProfiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StaffAccountEditor
{
    public function updateStudent(Account $actor, int $id, array $values): Account
    {
        return AuditTrail::forActor($actor, function () use ($actor, $id, $values) {
            $account = app(AccountProfiles::class)->editable($actor, $id, 'student');
            $profile = $account->student;
            $defaults = ['dateOfBirth' => '', 'contactNum' => '', 'email' => '', 'enrollmentStatus' => 'Regular', 'enrollmentYear' => '', 'firstName' => '', 'gender' => '', 'lastName' => '', 'libraryStatus' => '1', 'middleName' => '', 'note' => '', 'program' => '', 'schoolIdNumber' => '', 'yearLevel' => '', 'photo' => null, 'removeExistingPhoto' => false];
            $values = array_replace($defaults, array_intersect_key($values, $defaults));
            $values['userId'] = $account->id;
            $values['studentId'] = $profile->id;
            $values['dateOfBirth'] = $values['dateOfBirth'] ?? null;
            foreach ($values as $field => $value) {
                if (is_string($value)) {
                    $values[$field] = SanitizeInput::clean($value);
                }
            }
            $validation = app(StaffAccountValidation::class);
            Validator::make($values, $validation->studentUpdate($values))->validate();
            $input = (object) $values;
            $images = app(ProfileImages::class);
            $oldPhoto = $profile->getRawOriginal('image_url');
            $newPhoto = $images->prepare('student', $values['photo']);
            $imagePathToSave = $newPhoto ?? ($values['removeExistingPhoto'] ? null : $oldPhoto);
            $targetRoleName = ($values['role'] ?? '') === 'librarian_head' || ($values['role'] ?? '') === 'head_librarian' ? 'Head Librarian' : 'Librarian';
            try {
                app(AccountManagement::class)->updateProfile($actor, (int) $account->id, [
                    'first_name' => $input->firstName, 'middle_name' => $input->middleName ?: null,
                    'last_name' => $input->lastName, 'contact_num' => $input->contactNum ?: null,
                    'email' => $input->email, 'school_id_number' => $input->schoolIdNumber, 'image_url' => $imagePathToSave,
                    'gender' => $input->gender ?: null, 'date_of_birth' => $validation->normalizeBirth($values['dateOfBirth']),
                    'program' => $input->program, 'year_level' => $input->yearLevel,
                    'enrollment_status' => $input->enrollmentStatus ?: null, 'enrollment_year' => $input->enrollmentYear ?: null,
                    'library_status_id' => (int) $input->libraryStatus, 'note' => $input->note ?: null,
                ], true);
            } catch (\Throwable $exception) {
                $images->discard($newPhoto);
                if ($exception instanceof ValidationException) {
                    throw ValidationException::withMessages(app(StaffAccountValidation::class)->formErrors($exception));
                }
                DatabaseConflicts::rethrow($exception, ['email' => 'email', 'school_id_number' => 'schoolIdNumber', 'username' => 'schoolIdNumber']);
            }
            if ($oldPhoto && $oldPhoto !== $imagePathToSave) {
                DB::afterCommit(fn () => $images->discard($oldPhoto));
            }

            return $account->fresh('student');
        }, 'account.student.update');
    }

    public function updateLibrarian(Account $actor, int $id, array $values): Account
    {
        return AuditTrail::forActor($actor, function () use ($actor, $id, $values) {
            $account = app(AccountProfiles::class)->editable($actor, $id, 'librarian');
            $profile = $account->librarian;
            $defaults = ['dateOfBirth' => '', 'contactNum' => '', 'email' => '', 'firstName' => '', 'lastName' => '', 'middleName' => '', 'permissions' => [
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
            ], 'role' => '', 'schoolIdNumber' => '', 'photo' => null, 'removeExistingPhoto' => false];
            $values = array_replace($defaults, array_intersect_key($values, $defaults));
            $values['userId'] = $account->id;
            $values['librarianId'] = $profile->id;
            foreach ($values as $field => $value) {
                if (is_string($value)) {
                    $values[$field] = SanitizeInput::clean($value);
                }
            }
            $validation = app(StaffAccountValidation::class);
            Validator::make($values, $validation->librarianUpdate($values))->validate();
            $input = (object) $values;
            $images = app(ProfileImages::class);
            $oldPhoto = $profile->getRawOriginal('image_url');
            $newPhoto = $images->prepare('librarian', $values['photo']);
            $imagePathToSave = $newPhoto ?? ($values['removeExistingPhoto'] ? null : $oldPhoto);
            $targetRoleName = ($values['role'] ?? '') === 'librarian_head' || ($values['role'] ?? '') === 'head_librarian' ? 'Head Librarian' : 'Librarian';
            try {
                app(AccountManagement::class)->updateProfile($actor, (int) $account->id, [
                    'first_name' => $input->firstName, 'middle_name' => $input->middleName ?: null,
                    'last_name' => $input->lastName, 'contact_num' => $input->contactNum ?: null,
                    'email' => $input->email, 'school_id_number' => $input->schoolIdNumber, 'image_url' => $imagePathToSave,
                    'role' => $targetRoleName, 'permissions' => $validation->permissions($input->permissions),
                ], true);
            } catch (\Throwable $exception) {
                $images->discard($newPhoto);
                if ($exception instanceof ValidationException) {
                    throw ValidationException::withMessages(app(StaffAccountValidation::class)->formErrors($exception));
                }
                DatabaseConflicts::rethrow($exception, ['email' => 'email', 'school_id_number' => 'schoolIdNumber', 'username' => 'schoolIdNumber']);
            }
            if ($oldPhoto && $oldPhoto !== $imagePathToSave) {
                DB::afterCommit(fn () => $images->discard($oldPhoto));
            }

            return $account->fresh('librarian');
        }, 'account.librarian.update');
    }
}
