<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Account;
use App\Queries\ApplicantListQuery;
use App\Services\ApplicantReview;
use App\Services\EmployeeRoleService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', [
    'title' => 'User Management',
    'subpage' => 'Account Approvals',
    'activepageRoute' => 'admin.user-management.approvals',
])]
class UserApprovals extends Component
{
    use WithPagination;

    public string $activeTab = 'Pending';

    public string $search = '';

    public int $perPage = 10;

    public array $selectedIds = [];

    public ?array $reviewingApplicant = null;

    #[Validate('nullable|string|max:2000')]
    public string $rejectionRemarks = '';

    /**
     * Keyset pagination cursor cache: maps page number -> last seen account ID from previous page
     * so sequential/visited page queries jump directly via WHERE accounts.id < $lastSeenId.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $pageCursors = [];

    public function updatingSearch(): void
    {
        $this->pageCursors = [];
        $this->resetPage();
    }

    public function updatedPerPage(int|string $value): void
    {
        $this->perPage = in_array((int) $value, [5, 10, 25, 50], true) ? (int) $value : 10;
        $this->pageCursors = [];
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        if (! in_array($tab, ['Pending', 'Not Approved', 'Approved', 'All'], true)) {
            return;
        }

        $this->activeTab = $tab;
        $this->selectedIds = [];
        $this->pageCursors = [];
        $this->resetPage();
    }

    public function toggleSelectAll(array $ids): void
    {
        $visibleIds = $this->readQuery()->selectableIds($ids);

        $selected = array_map('strval', $this->selectedIds);
        $allSelected = $visibleIds !== [] && count(array_diff($visibleIds, $selected)) === 0;

        $this->selectedIds = $allSelected
            ? array_values(array_diff($selected, $visibleIds))
            : array_values(array_unique([...$selected, ...$visibleIds]));
    }

    public function openReview(int $accountId): void
    {
        $mapped = $this->readQuery()->review($accountId);
        if ($mapped) {
            $this->reviewingApplicant = $mapped;
            $this->rejectionRemarks = $mapped['remarks'] ?? '';
        }
    }

    public function closeReview(): void
    {
        $this->reviewingApplicant = null;
        $this->rejectionRemarks = '';
    }

    public function approveApplicant(int $accountId): void
    {
        $this->reviewApplicants([$accountId], 'approved');
    }

    public function rejectApplicant(int $accountId): void
    {
        $this->validate();
        $this->reviewApplicants([$accountId], 'rejected', $this->rejectionRemarks);
    }

    public function blockApplicant(int $accountId): void
    {
        $this->reviewApplicants([$accountId], 'blocked');
    }

    public function bulkApprove(): void
    {
        $this->reviewApplicants(array_values(array_unique(array_map('intval', $this->selectedIds))), 'approved');
    }

    public function bulkReject(): void
    {
        $this->reviewApplicants(array_values(array_unique(array_map('intval', $this->selectedIds))), 'rejected');
    }

    private function reviewApplicants(array $ids, string $decision, string $remarks = ''): void
    {
        abort_unless(EmployeeRoleService::canEditStudent(), 403);
        if (! $ids) {
            return;
        }
        $accounts = app(ApplicantReview::class)->review(auth()->user(), $ids, $decision, $remarks);
        $count = $accounts->count();
        $skipped = count($ids) - $count;
        $this->selectedIds = [];
        $this->pageCursors = [];
        $this->closeReview();
        $this->dispatch('toast', message: "{$count} student account(s) {$decision}.".($skipped ? " {$skipped} skipped (no longer pending or missing a document)." : ''), type: $count ? 'success' : 'error');
    }

    /**
     * Resolve the keyset cursor (last seen account ID from page $targetPage - 1)
     * so we can query the next page using WHERE accounts.id < $lastSeenId without scanning past rows.
     */
    public function render()
    {
        $data = (new ApplicantListQuery(auth()->user(), $this->only(['activeTab', 'search', 'perPage', 'pageCursors'])))->data((int) $this->getPage());
        $this->pageCursors = $data['pageCursors'];

        return view('livewire.pages.dashboard.user-approvals', $data);
    }

    private function readQuery(): ApplicantListQuery
    {
        return new ApplicantListQuery(auth()->user(), $this->only(['activeTab', 'search', 'perPage', 'pageCursors']));
    }
}
