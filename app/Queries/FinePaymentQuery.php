<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Fine;
use App\Models\Student;
use App\Services\EmployeeRoleService;
use App\Services\FineService;
use Illuminate\Support\Facades\Validator;

class FinePaymentQuery
{
    public function selectedFine(?Account $actor, ?int $studentId, ?int $fineId): Fine
    {
        $this->authorize($actor);

        return Fine::with(['fineType', 'transaction.book.bookDetail.bookData'])
            ->where('student_id', $studentId)->where('fine_status', 'unpaid')
            ->whereHas('transaction', fn ($query) => $query->where(fn ($q) => $q->whereNotNull('return_date')->orWhereNotNull('lost_at')))
            ->whereHas('fineType', fn ($query) => $query->where('name', 'Overdue'))
            ->findOrFail($fineId);
    }

    public function data(?Account $actor, ?int $studentId, string $search, string $paymentDate, ?int $fineId = null): array
    {
        $this->authorize($actor);
        $students = strlen(trim($search)) >= 2 ? Student::where(function ($query) use ($search) {
            $term = '%'.trim($search).'%';
            $query->where('school_id_number', 'like', $term)->orWhere('first_name', 'like', $term)->orWhere('last_name', 'like', $term);
        })->limit(10)->get() : collect();
        $student = $studentId ? Student::find($studentId) : null;
        $activeLoans = $student ? $student->borrowingTransactions()
            ->with('book.bookDetail.bookData')->whereNull('return_date')->whereNull('lost_at')->orderBy('due_date')->orderBy('id')->paginate(20, ['*'], 'payment_loans') : collect();
        $finesQuery = $student ? Fine::with(['transaction.book.bookDetail.bookData', 'fineType'])
            ->where('student_id', $student->id)->where('fine_status', 'unpaid')
            ->whereHas('transaction', fn ($query) => $query->where(fn ($q) => $q->whereNotNull('return_date')->orWhereNotNull('lost_at')))
            ->whereHas('fineType', fn ($query) => $query->where('name', 'Overdue')) : null;
        $fine = $finesQuery && $fineId ? (clone $finesQuery)->find($fineId) : null;
        $fines = $finesQuery ? $finesQuery->orderBy('id')->paginate(20, ['*'], 'payment_fines') : collect();
        $fineCount = $finesQuery ? $fines->total() : 0;
        $calculation = null;
        if ($fine && $paymentDate && Validator::make(['date' => $paymentDate], ['date' => 'date_format:Y-m-d'])->passes()) {
            try {
                $calculation = app(FineService::class)->paymentCalculation($fine, $paymentDate);
            } catch (\DomainException $e) {
            }
        }

        return compact('students', 'student', 'activeLoans', 'fines', 'fine', 'calculation', 'fineCount');
    }

    private function authorize(?Account $actor): void
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canManageFines($actor), 403);
    }

    public function student(?Account $actor, int $id): Student
    {
        $this->authorize($actor);

        return Student::findOrFail($id);
    }

    public function studentByCode(?Account $actor, string $code): ?Student
    {
        $this->authorize($actor);

        return Student::where('school_id_number', $code)->first() ?? (ctype_digit($code) ? Student::find((int) $code) : null);
    }
}
