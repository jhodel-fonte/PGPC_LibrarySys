<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\EmployeeRoleService;

class StudentListQuery
{
    private const SORTABLE_COLUMNS = ['id', 'student', 'id_number', 'program', 'status', 'last_login'];

    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canViewStudents($actor), 403);
        $defaults = [
            'search' => '',
            'activeTab' => 'ALL',
            'perPage' => 10,
            'sort' => [
                'column' => 'id',
                'direction' => 'desc',
            ],
            'filterStatus' => '',
            'filterProgram' => '',
            'filterYearLevel' => '',
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    private function buildQuery()
    {
        $isSuperAdmin = EmployeeRoleService::isAdmin($this->actor);
        $isDeletedTab = $isSuperAdmin && $this->filters['activeTab'] === 'Deleted';

        if (! $isSuperAdmin && $this->filters['activeTab'] === 'Deleted') {
            $this->filters['activeTab'] = 'ALL';
        }

        if ($isDeletedTab) {
            $query = Account::withTrashed()
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Student', 'Member']))
                ->where(function ($q) {
                    $q->whereNotNull('accounts.deleted_at')
                        ->orWhereHas('student', fn ($sq) => $sq->onlyTrashed());
                })
                ->with([
                    'role',
                    'status',
                    'student' => fn ($q) => $q->withTrashed(),
                ]);
        } else {
            // Strictly exclude soft-deleted accounts and soft-deleted student profiles
            $query = Account::query()
                ->whereNull('accounts.deleted_at')
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Student', 'Member']))
                ->whereHas('student', fn ($sq) => $sq->whereNull('deleted_at'))
                ->with([
                    'role',
                    'status',
                    'student',
                ]);
        }

        // 1. Tab quick filter (for non-Deleted tabs)
        if (! $isDeletedTab) {
            if ($this->filters['activeTab'] === 'Active') {
                $query->whereHas('status', fn ($q) => $q->where('status_name', 'Active'));
            } elseif ($this->filters['activeTab'] === 'Inactive') {
                $query->whereHas('status', fn ($q) => $q->where('status_name', 'Inactive'));
            } elseif ($this->filters['activeTab'] === 'Suspended') {
                $query->whereHas('status', fn ($q) => $q->whereIn('status_name', ['Locked', 'Suspended']));
            }
        }

        // 2. Dropdown filters
        if (! empty($this->filters['filterStatus'])) {
            $query->whereHas('status', fn ($q) => $q->where('status_name', $this->filters['filterStatus']));
        }

        if (! empty($this->filters['filterProgram'])) {
            $query->whereHas('student', fn ($q) => ($isDeletedTab ? $q->withTrashed() : $q)->where('program', $this->filters['filterProgram']));
        }

        if (! empty($this->filters['filterYearLevel'])) {
            $query->whereHas('student', fn ($q) => ($isDeletedTab ? $q->withTrashed() : $q)->where('year_level', $this->filters['filterYearLevel']));
        }

        // 3. Search filter
        if (! empty($this->filters['search'])) {
            $search = trim($this->filters['search']);
            $query->where(function ($q) use ($search, $isDeletedTab) {
                $q->where('accounts.username', 'like', "%{$search}%")
                    ->orWhere('accounts.email', 'like', "%{$search}%")
                    ->orWhereHas('student', function ($sq) use ($search, $isDeletedTab) {
                        if ($isDeletedTab) {
                            $sq->withTrashed();
                        }
                        $sq->where(function ($sub) use ($search) {
                            $sub->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('school_id_number', 'like', "%{$search}%")
                                ->orWhere('program', 'like', "%{$search}%");
                        });
                    });
            });
        }

        // 4. Sorting
        $sortColumn = in_array($this->filters['sort']['column'] ?? null, self::SORTABLE_COLUMNS, true) ? $this->filters['sort']['column'] : 'id';
        $sortDirection = in_array($this->filters['sort']['direction'] ?? null, ['asc', 'desc'], true) ? $this->filters['sort']['direction'] : 'desc';

        if ($sortColumn === 'student') {
            $query->leftJoin('students', 'accounts.id', '=', 'students.account_id')
                ->select('accounts.*')
                ->orderBy('students.last_name', $sortDirection)
                ->orderBy('students.first_name', $sortDirection);
        } elseif ($sortColumn === 'id_number') {
            $query->leftJoin('students', 'accounts.id', '=', 'students.account_id')
                ->select('accounts.*')
                ->orderBy('students.school_id_number', $sortDirection);
        } elseif ($sortColumn === 'program') {
            $query->leftJoin('students', 'accounts.id', '=', 'students.account_id')
                ->select('accounts.*')
                ->orderBy('students.program', $sortDirection);
        } elseif ($sortColumn === 'status') {
            $query->leftJoin('account_statuses', 'accounts.status_id', '=', 'account_statuses.id')
                ->select('accounts.*')
                ->orderBy('account_statuses.status_name', $sortDirection);
        } else {
            $query->orderBy("accounts.{$sortColumn}", $sortDirection);
        }

        return $query->orderBy('accounts.id', $sortDirection);
    }

    public function exportSheets(): array
    {
        abort_unless(EmployeeRoleService::canViewStudents($this->actor), 403);
        $query = $this->buildQuery();

        return ['Students' => (function () use ($query) {
            yield ['Student ID', 'First name', 'Last name', 'Email', 'Program', 'Year level', 'Status'];
            foreach ($query->lazy(200) as $account) {
                $student = $account->student;
                yield [$student?->school_id_number, $student?->first_name, $student?->last_name, $account->email, $student?->program, $student?->year_level, $account->status?->status_name];
            }
        })()];
    }

    public function data(): array
    {
        $students = $this->buildQuery()->paginate($this->filters['perPage']);

        // Calculate count metrics for tabs (strictly excluding soft-deleted accounts from non-Deleted counts)
        $baseStudentQuery = Account::query()
            ->whereNull('accounts.deleted_at')
            ->whereHas('role', fn ($q) => $q->whereIn('name', ['Student', 'Member']))
            ->whereHas('student', fn ($sq) => $sq->whereNull('deleted_at'));

        $counts = $baseStudentQuery->leftJoin('account_statuses', 'accounts.status_id', '=', 'account_statuses.id')
            ->selectRaw("count(*) as total, sum(case when account_statuses.status_name = 'Active' then 1 else 0 end) as active, sum(case when account_statuses.status_name = 'Inactive' then 1 else 0 end) as inactive, sum(case when account_statuses.status_name in ('Locked', 'Suspended') then 1 else 0 end) as locked")
            ->first();
        $totalStudents = (int) $counts->total;
        $activeStudents = (int) $counts->active;
        $inactiveStudents = (int) $counts->inactive;
        $lockedStudents = (int) $counts->locked;

        $deletedStudents = EmployeeRoleService::isAdmin($this->actor)
            ? Account::withTrashed()
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Student', 'Member']))
                ->where(function ($q) {
                    $q->whereNotNull('accounts.deleted_at')
                        ->orWhereHas('student', fn ($sq) => $sq->onlyTrashed());
                })
                ->count()
            : 0;

        $programs = config('settings.college.programs', []);
        $yearLevels = ['1st Year', '2nd Year', '3rd Year', '4th Year'];

        return [
            'students' => $students,
            'totalStudents' => $totalStudents,
            'activeStudents' => $activeStudents,
            'inactiveStudents' => $inactiveStudents,
            'lockedStudents' => $lockedStudents,
            'deletedStudents' => $deletedStudents,
            'programs' => $programs,
            'yearLevels' => $yearLevels,
        ];
    }

    public function pageIds(): array
    {
        return $this->buildQuery()->withoutEagerLoads()->paginate($this->filters['perPage'])->getCollection()->modelKeys();
    }
}
