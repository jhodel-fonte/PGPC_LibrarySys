<?php

namespace App\Jobs;

use App\Mail\StudentImportInvitation;
use App\Models\Account;
use App\Models\StudentImport;
use App\Models\StudentImportRow;
use App\Services\AuditTrail;
use App\Services\EmployeeRoleService;
use App\Support\EmailUrl;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

class SendStudentImportInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $rowId) {}

    public function handle(): void
    {
        $reference = StudentImportRow::findOrFail($this->rowId);
        if ($reference->email_status !== 'pending' || ! $reference->account_id) {
            return;
        }
        $import = StudentImport::findOrFail($reference->student_import_id);
        $actor = Account::find($import->uploaded_by);
        AuditTrail::forActor($actor, function () use ($actor) {
            abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canCreateStudent($actor), 403);
            DB::transaction(function () {
                $row = StudentImportRow::lockForUpdate()->findOrFail($this->rowId);
                if ($row->email_status !== 'pending' || ! $row->account_id) {
                    return;
                }
                $account = Account::findOrFail($row->account_id);
                $token = Password::broker()->createToken($account);
                $url = EmailUrl::route('password.reset', ['token' => $token, 'email' => $account->email]);
                Mail::to($account->email)->send(new StudentImportInvitation($account, $url));
                $row->update(['email_status' => 'sent', 'email_error' => null]);
            });
        }, 'student_import.invitation');
    }

    public function failed(?Throwable $exception): void
    {
        StudentImportRow::whereKey($this->rowId)->where('email_status', 'pending')->update(['email_status' => 'failed', 'email_error' => 'Invitation delivery failed. Retry from the import page.']);
    }
}
