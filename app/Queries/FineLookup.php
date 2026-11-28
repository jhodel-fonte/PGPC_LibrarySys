<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Fine;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class FineLookup
{
    private function staff(Account $actor): bool
    {
        abort_if($actor->isDeactivated(), 403);
        return EmployeeRoleService::canManageFines($actor);
    }

    public function forStudent(Account $actor, string $schoolId): Collection
    {
        $staff = $this->staff($actor);
        $student = Student::where('school_id_number', $schoolId)
            ->when(! $staff, fn ($q) => $q->where('account_id', $actor->id))->firstOrFail();
        return $this->query($actor, $staff)->where('student_id', $student->id)->orderBy('id')->get();
    }

    public function find(Account $actor, int $id): Fine
    {
        return $this->query($actor, $this->staff($actor))->findOrFail($id);
    }

    private function query(Account $actor, bool $staff): Builder
    {
        abort_unless($staff || ($actor->isStudent() && $actor->isApprovedStudent()), 403);
        return Fine::with(['student', 'fineType',
            'transaction.book' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail' => fn ($q) => $q->withTrashed(),
            'transaction.book.bookDetail.bookData' => fn ($q) => $q->withTrashed(),
        ])->when(! $staff, fn ($q) => $q->whereHas('student', fn ($s) => $s->where('account_id', $actor->id)));
    }
}
