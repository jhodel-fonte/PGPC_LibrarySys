<?php

namespace App\Services;

use App\Jobs\ProcessStudentImport;
use App\Jobs\SendStudentImportInvitation;
use App\Models\Account;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\StudentImportRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class StudentImportProcessor
{
    public function process(int $importId): void
    {
        $import = StudentImport::findOrFail($importId);
        if ($import->status !== 'importing') {
            return;
        }
        $actor = Account::find($import->uploaded_by);
        AuditTrail::forActor($actor, function () use ($actor, $import) {
            abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canCreateStudent($actor), 403);

            if (DB::connection(config('queue.connections.database.connection'))->getName() !== DB::connection()->getName()) {
                throw new \LogicException('Invitation jobs and imported accounts must use the same database connection.');
            }
            if ($import->status !== 'importing') {
                return;
            }
            $role = DB::table('roles')->where('name', 'Student')->value('id');
            $status = DB::table('account_statuses')->where('status_name', 'Active')->value('id');
            $libraryStatus = DB::table('library_statuses')->where('status', 'Active')->value('id');
            if (! $role || ! $status || ! $libraryStatus) {
                throw new \RuntimeException('Student role or active status is not configured.');
            }
            $ids = $import->rows()->where('status', 'pending')->orderBy('id')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                if ($import->fresh()->status !== 'importing') {
                    return;
                }
                try {
                    AuditTrail::transaction('Student imported', function () use ($import, $id, $role, $status, $libraryStatus) {
                        $current = StudentImport::lockForUpdate()->findOrFail($import->id);
                        if ($current->status !== 'importing') {
                            return null;
                        }
                        $row = StudentImportRow::lockForUpdate()->findOrFail($id);
                        if ($row->status !== 'pending') {
                            return null;
                        }
                        $data = $row->data;
                        $email = $data['email'] ?: null;
                        $credentials = UserService::generateCredentials($data, 'student');
                        $username = $credentials['username'];
                        if (Account::withTrashed()->whereRaw('LOWER(username) = ?', [mb_strtolower($username)])->exists()) {
                            throw new \RuntimeException('Generated username is already in use.');
                        }
                        $account = Account::create(['role_id' => $role, 'status_id' => $status, 'username' => $username,
                            'email' => $email, 'password_hash' => Hash::make($credentials['password']),
                            'password_changed_at' => $credentials['force_change'] ? null : now(), 'password_change_reminder' => $credentials['force_change'], 'is_email_verified' => false]);
                        if (! $email) {
                            $account->forceFill(['setup_email_required' => true])->save();
                        }
                        Student::create(array_merge(collect($data)->only(['school_id_number', 'first_name', 'middle_name', 'last_name', 'program', 'year_level', 'contact_num', 'gender', 'date_of_birth'])->all(),
                            ['account_id' => $account->id, 'library_status_id' => $libraryStatus]));
                        $row->update(['status' => 'imported', 'account_id' => $account->id, 'email_status' => $email ? 'pending' : 'email_required']);
                        if ($email) {
                            SendStudentImportInvitation::dispatch($row->id)->onConnection('database')->beforeCommit();
                        }
                    });
                } catch (Throwable $exception) {
                    $rejected = AuditTrail::transaction('Student import row rejected', function () use ($import, $id) {
                        $header = StudentImport::lockForUpdate()->findOrFail($import->id);
                        if ($header->status !== 'importing') {
                            return false;
                        }
                        $row = StudentImportRow::lockForUpdate()->findOrFail($id);
                        if ($row->status !== 'pending') {
                            return false;
                        }
                        $row->update(['status' => 'failed', 'error' => 'Could not create student. Check for a duplicate ID, username, or email.']);

                        return true;
                    });
                    if ($rejected) {
                        AuditTrail::security('student_import.row', 'failed', $actor, ['import_id' => $import->id, 'reason' => 'row_rejected'], 'business');
                    }
                    report($exception);
                }
            }
            AuditTrail::transaction('Student import batch completed', function () use ($import) {
                $current = StudentImport::lockForUpdate()->findOrFail($import->id);
                if ($current->status !== 'importing') {
                    return;
                }
                if ($current->rows()->where('status', 'pending')->exists()) {
                    ProcessStudentImport::dispatch($current->id)->onConnection('database')->beforeCommit();
                } else {
                    $current->update(['status' => 'completed']);
                }
            });

        }, 'student_import.process');
    }
}
