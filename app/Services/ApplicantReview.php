<?php

namespace App\Services;

use App\Models\Account;
use App\Models\RegistrationEmailBlocklist;
use App\Models\Student;
use App\Mail\AccountApprovalResultEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class ApplicantReview
{
    public function review(?Account $actor, array $ids, string $decision, string $remarks = ''): Collection
    {
        return AuditTrail::forActor($actor, fn () => $this->performReview($actor, $ids, $decision, $remarks), 'applicant.review');
    }

    private function performReview(?Account $actor, array $ids, string $decision, string $remarks = ''): Collection
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canEditStudent($actor), 403);
        Validator::make(compact('ids', 'decision', 'remarks'), [
            'ids' => 'required|array|min:1|max:100', 'ids.*' => 'required|integer|distinct|min:1',
            'decision' => 'required|in:approved,rejected,blocked', 'remarks' => 'string|max:2000',
        ])->validate();
        if (\Illuminate\Support\Facades\DB::connection(config('queue.connections.database.connection'))->getName() !== \Illuminate\Support\Facades\DB::connection()->getName()) {
            throw new \LogicException('Approval mail and applicant records must use the same database connection.');
        }
        $accounts = AuditTrail::transaction('Applicant '.$decision, function () use ($actor, $ids, $decision, $remarks) {
            Student::whereIn('account_id', $ids)->orderBy('id')->lockForUpdate()->get();
            
            $accounts = Account::with('student')->whereIn('id', $ids)->where('status_id', 4)
                ->whereHas('role', fn ($q) => $q->where('name', 'Student'))
                ->whereHas('student')->orderBy('id')->lockForUpdate()->get();
            $reviewed = collect();

            foreach ($accounts as $account) {
                if ($decision === 'approved' && ! $account->student->verification_document_path) continue;
                $account->update(['status_id' => match ($decision) { 'approved' => 1, 'rejected' => 5, 'blocked' => 2 }]);
                $note = match ($decision) {
                    'approved' => null,
                    'rejected' => trim($remarks) ?: 'Please upload a clearer verification document.',
                    'blocked' => 'Registration rejected. This email is temporarily blocked from registration.',
                };
                $account->student->update(['verified_at' => now(), 'verified_by' => $actor->id,
                    'verification_remarks' => $note] + ($decision === 'approved' ? ['library_status_id' => 1] : []));

                if ($decision === 'blocked') {
                    $block = RegistrationEmailBlocklist::ban($account->email);
                    $note = 'Your email is temporarily blocked from registration until '.$block->expires_at->format('M d, Y').'.';
                }

                if ($account->email) Mail::to($account->email)->queue(
                    (new AccountApprovalResultEmail($account->fresh('student'), $decision, $note))->onConnection('database')->beforeCommit()
                );
                $reviewed->push($account);
            }
            return $reviewed;
        });
        return $accounts;
    }
}
