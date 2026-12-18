<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\EmployeeRoleService;

class LibrarianListQuery
{
    private const SORTABLE_COLUMNS = ['id', 'staff', 'id_number', 'role', 'status', 'last_login'];

    private array $filters;

    public function __construct(private readonly ?Account $actor, array $filters = [])
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canViewLibrarians($actor), 403);
        $defaults = [
            'search' => '',
            'activeTab' => 'ALL',
            'perPage' => 10,
            'sort' => [
                'column' => 'id',
                'direction' => 'desc',
            ],
            'filterStatus' => '',
            'filterRole' => '',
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
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Librarian', 'Head Librarian']))
                ->where(function ($q) {
                    $q->whereNotNull('accounts.deleted_at')
                        ->orWhereHas('librarian', fn ($lq) => $lq->onlyTrashed());
                })
                ->with([
                    'role',
                    'status',
                    'librarian' => fn ($q) => $q->withTrashed(),
                ]);
        } else {
            // Strictly exclude soft-deleted accounts and soft-deleted librarian profiles
            $query = Account::query()
                ->whereNull('accounts.deleted_at')
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Librarian', 'Head Librarian']))
                ->whereHas('librarian', fn ($lq) => $lq->whereNull('deleted_at'))
                ->with([
                    'role',
                    'status',
                    'librarian',
                ]);
        }

        // 1. Tab quick filter (for non-Deleted tabs)
        if (! $isDeletedTab) {
            if ($this->filters['activeTab'] === 'Head Librarian') {
                $query->whereHas('role', fn ($q) => $q->where('name', 'Head Librarian'));
            } elseif ($this->filters['activeTab'] === 'Librarian') {
                $query->whereHas('role', fn ($q) => $q->where('name', 'Librarian'));
            }
        }

        // 2. Dropdown filters
        if (! empty($this->filters['filterStatus'])) {
            $query->whereHas('status', fn ($q) => $q->where('status_name', $this->filters['filterStatus']));
        }

        if (! empty($this->filters['filterRole'])) {
            $query->whereHas('role', fn ($q) => $q->where('name', $this->filters['filterRole']));
        }

        // 3. Search filter
        if (! empty($this->filters['search'])) {
            $search = trim($this->filters['search']);
            $query->where(function ($q) use ($search, $isDeletedTab) {
                $q->where('accounts.username', 'like', "%{$search}%")
                    ->orWhere('accounts.email', 'like', "%{$search}%")
                    ->orWhereHas('librarian', function ($lq) use ($search, $isDeletedTab) {
                        if ($isDeletedTab) {
                            $lq->withTrashed();
                        }
                        $lq->where(function ($sub) use ($search) {
                            $sub->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('school_id_number', 'like', "%{$search}%")
                                ->orWhere('contact_num', 'like', "%{$search}%");
                        });
                    });
            });
        }

        // 4. Sorting
        $sortColumn = in_array($this->filters['sort']['column'] ?? null, self::SORTABLE_COLUMNS, true)
            ? $this->filters['sort']['column']
            : 'id';
        $sortDirection = in_array($this->filters['sort']['direction'] ?? null, ['asc', 'desc'], true)
            ? $this->filters['sort']['direction']
            : 'desc';

        if ($sortColumn === 'staff') {
            $query->leftJoin('librarians', 'accounts.id', '=', 'librarians.account_id')
                ->select('accounts.*')
                ->orderBy('librarians.last_name', $sortDirection)
                ->orderBy('librarians.first_name', $sortDirection);
        } elseif ($sortColumn === 'id_number') {
            $query->leftJoin('librarians', 'accounts.id', '=', 'librarians.account_id')
                ->select('accounts.*')
                ->orderBy('librarians.school_id_number', $sortDirection);
        } elseif ($sortColumn === 'role') {
            $query->leftJoin('roles', 'accounts.role_id', '=', 'roles.id')
                ->select('accounts.*')
                ->orderBy('roles.name', $sortDirection);
        } elseif ($sortColumn === 'status') {
            $query->leftJoin('account_statuses', 'accounts.status_id', '=', 'account_statuses.id')
                ->select('accounts.*')
                ->orderBy('account_statuses.status_name', $sortDirection);
        } else {
            $query->orderBy("accounts.{$sortColumn}", $sortDirection);
        }

        return $query->orderBy('accounts.id', $sortDirection);
    }

    public function data(): array
    {
        $librarians = $this->buildQuery()->paginate($this->filters['perPage']);

        // Metrics for tabs (strictly excluding soft-deleted accounts from non-Deleted counts)
        $baseLibrarianQuery = Account::query()
            ->whereNull('accounts.deleted_at')
            ->whereHas('role', fn ($q) => $q->whereIn('name', ['Librarian', 'Head Librarian']))
            ->whereHas('librarian', fn ($lq) => $lq->whereNull('deleted_at'));

        $counts = $baseLibrarianQuery->join('roles', 'accounts.role_id', '=', 'roles.id')
            ->selectRaw("count(*) as total, sum(case when roles.name = 'Head Librarian' then 1 else 0 end) as heads, sum(case when roles.name = 'Librarian' then 1 else 0 end) as regular")
            ->first();
        $totalLibrarians = (int) $counts->total;
        $headLibrarians = (int) $counts->heads;
        $regularLibrarians = (int) $counts->regular;

        $deletedLibrarians = EmployeeRoleService::isAdmin($this->actor)
            ? Account::withTrashed()
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['Librarian', 'Head Librarian']))
                ->where(function ($q) {
                    $q->whereNotNull('accounts.deleted_at')
                        ->orWhereHas('librarian', fn ($lq) => $lq->onlyTrashed());
                })
                ->count()
            : 0;

        return [
            'librarians' => $librarians,
            'totalLibrarians' => $totalLibrarians,
            'headLibrarians' => $headLibrarians,
            'regularLibrarians' => $regularLibrarians,
            'deletedLibrarians' => $deletedLibrarians,
        ];
    }

    public function pageIds(): array
    {
        return $this->buildQuery()->withoutEagerLoads()->paginate($this->filters['perPage'])->getCollection()->modelKeys();
    }
}
