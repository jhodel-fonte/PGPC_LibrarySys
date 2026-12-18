<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\EmployeeRoleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ApplicantListQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canViewStudents($actor), 403);
        $defaults = [
            'activeTab' => 'Pending',
            'search' => '',
            'perPage' => 10,
            'pageCursors' => [],
        ];
        $this->filters = QueryFilters::normalize($filters, $defaults);
        $this->filters['perPage'] = max(1, min(100, (int) ($this->filters['perPage'] ?? 10)));
    }

    protected function baseStudentsQuery(): Builder
    {
        return Account::query()
            ->whereNull('accounts.deleted_at')
            ->whereHas('role', fn (Builder $q) => $q->where('name', 'Student'))
            ->whereHas('student', fn (Builder $q) => $q->whereNull('students.deleted_at'));
    }

    protected function applyTabFilter(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'Pending' => $query->where('accounts.status_id', 4),
            'Not Approved' => $query->where('accounts.status_id', 5),
            'Approved' => $query->where('accounts.status_id', 1),
            default => $query->whereIn('accounts.status_id', [1, 4, 5]),
        };
    }

    protected function applySearchFilter(Builder $query): Builder
    {
        $term = trim($this->filters['search']);
        if ($term === '') {
            return $query;
        }

        $like = '%'.strtolower($term).'%';

        return $query->where(function (Builder $q) use ($like) {
            $q->whereRaw('LOWER(accounts.username) LIKE ?', [$like])
                ->orWhereRaw('LOWER(accounts.email) LIKE ?', [$like])
                ->orWhereHas('student', function (Builder $sq) use ($like) {
                    $sq->whereRaw('LOWER(students.first_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(students.last_name) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(CONCAT(students.first_name, ' ', students.last_name)) LIKE ?", [$like])
                        ->orWhereRaw('LOWER(students.school_id_number) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(students.program) LIKE ?', [$like]);
                });
        });
    }

    protected function resolveCursorForPage(Builder $filteredQuery, int $targetPage): ?int
    {
        if ($targetPage <= 1) {
            return null;
        }

        if (isset($this->filters['pageCursors'][$targetPage])) {
            return (int) $this->filters['pageCursors'][$targetPage];
        }

        // Find the closest cached cursor before $targetPage so we only advance from the last known ID
        $startPage = 1;
        $cursorId = null;

        for ($p = $targetPage - 1; $p >= 2; $p--) {
            if (isset($this->filters['pageCursors'][$p])) {
                $startPage = $p;
                $cursorId = (int) $this->filters['pageCursors'][$p];
                break;
            }
        }

        for ($p = $startPage; $p < $targetPage; $p++) {
            $stepQuery = (clone $filteredQuery)->select('accounts.id')->orderByDesc('accounts.id');
            if ($cursorId !== null) {
                $stepQuery->where('accounts.id', '<', $cursorId);
            }

            $ids = $stepQuery->limit($this->filters['perPage'])->pluck('accounts.id');
            if ($ids->isEmpty()) {
                break;
            }

            $cursorId = (int) $ids->last();
            $this->filters['pageCursors'][$p + 1] = $cursorId;
        }

        return $cursorId;
    }

    protected function mapAccountToRow(Account $account): array
    {
        $student = $account->student;
        $fullName = $student
            ? trim($student->first_name.' '.($student->middle_name ? $student->middle_name.' ' : '').$student->last_name)
            : $account->username;

        $statusLabel = match ((int) $account->status_id) {
            4 => 'Pending',
            5 => 'Not Approved',
            1 => 'Approved',
            default => $account->status?->status_name ?? 'Pending',
        };

        $docPath = $student?->verification_document_path;
        $docUrl = $student?->verification_document_url;
        $isPdf = $docPath && str_ends_with(strtolower($docPath), '.pdf');

        $submittedAt = $student?->verification_submitted_at
            ? $student->verification_submitted_at->format('M d, Y · g:i A')
            : ($account->created_at ? $account->created_at->format('M d, Y · g:i A') : '—');

        return [
            'id' => $account->id,
            'name' => $fullName,
            'email' => $account->email ?? '—',
            'student_id' => $student?->school_id_number ?? '—',
            'program' => $student?->program ?? '—',
            'year_level' => $student?->year_level ?? '—',
            'contact' => $student?->contact_num ?: '—',
            'document_type' => $docPath ? $student->verification_document_type_label : 'No Document Uploaded',
            'document_file' => $docPath ? basename($docPath) : 'Waiting for student upload',
            'document_url' => $docUrl,
            'has_document' => ! empty($docPath),
            'is_pdf' => $isPdf,
            'submitted_at' => $submittedAt,
            'status' => $statusLabel,
            'remarks' => $student?->verification_remarks ?? '',
        ];
    }

    public function data(int $page): array
    {
        $this->filters['perPage'] = in_array($this->filters['perPage'], [5, 10, 25, 50], true) ? $this->filters['perPage'] : 10;
        $base = $this->baseStudentsQuery();

        // Status counts grouped in a single lightweight query
        $rawCounts = (clone $base)
            ->select('accounts.status_id', DB::raw('COUNT(*) as total'))
            ->whereIn('accounts.status_id', [1, 4, 5])
            ->groupBy('accounts.status_id')
            ->pluck('total', 'status_id');

        $pendingCount = (int) ($rawCounts[4] ?? 0);
        $notApprovedCount = (int) ($rawCounts[5] ?? 0);
        $approvedCount = (int) ($rawCounts[1] ?? 0);

        $counts = [
            'Pending' => $pendingCount,
            'Not Approved' => $notApprovedCount,
            'Approved' => $approvedCount,
            'All' => $pendingCount + $notApprovedCount + $approvedCount,
        ];

        $filteredQuery = $this->applySearchFilter(
            $this->applyTabFilter(clone $base, $this->filters['activeTab'])
        );

        $totalMatching = (clone $filteredQuery)->count();
        $lastPage = max(1, (int) ceil($totalMatching / $this->filters['perPage']));
        $currentPage = max(1, min((int) $page, $lastPage));

        // Keyset (Seek) Pagination: jump directly after the last seen ID on the previous page
        $cursorId = $this->resolveCursorForPage($filteredQuery, $currentPage);

        $pageQuery = (clone $filteredQuery)
            ->with(['student', 'status'])
            ->orderByDesc('accounts.id');

        if ($cursorId !== null) {
            $pageQuery->where('accounts.id', '<', $cursorId);
        }

        $accounts = $pageQuery->limit($this->filters['perPage'])->get();

        if ($accounts->isNotEmpty()) {
            $this->filters['pageCursors'][$currentPage + 1] = (int) $accounts->last()->id;
        }

        $mappedRows = $accounts->map(fn (Account $acc) => $this->mapAccountToRow($acc))->values();

        $paginator = new LengthAwarePaginator(
            $mappedRows,
            $totalMatching,
            $this->filters['perPage'],
            $currentPage,
            [
                'path' => request()->url(),
                'pageName' => 'page',
            ]
        );

        return [
            'filteredApplicants' => $mappedRows,
            'paginator' => $paginator,
            'counts' => $counts, 'pageCursors' => $this->filters['pageCursors'],
        ];
    }

    public function review(int $id): ?array
    {
        $account = $this->baseStudentsQuery()->with(['student', 'status'])->find($id);

        return $account ? $this->mapAccountToRow($account) : null;
    }

    public function selectableIds(array $ids): array
    {
        abort_if(count($ids) > 100, 422);

        return $this->applySearchFilter($this->applyTabFilter($this->baseStudentsQuery(), $this->filters['activeTab']))
            ->where('accounts.status_id', 4)->whereIn('accounts.id', array_map('intval', $ids))
            ->pluck('accounts.id')->map(fn ($id) => (string) $id)->all();
    }
}
