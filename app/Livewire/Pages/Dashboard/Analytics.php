<?php

namespace App\Livewire\Pages\Dashboard;

use App\Jobs\ExportSpreadsheet;
use App\Queries\AnalyticsQuery;
use App\Services\EmployeeRoleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'Analytics', 'subpage' => 'Operational & Circulation Statistics'])]
class Analytics extends Component
{
    #[Url]
    public string $section = '';

    public string $period = 'month';

    public string $trendProgram = '';

    public string $startDate = '';

    public string $endDate = '';

    #[Locked]
    public string $appliedPeriod = 'month';

    #[Locked]
    public string $appliedStart = '';

    #[Locked]
    public string $appliedEnd = '';

    public function mount(): void
    {
        abort_unless(EmployeeRoleService::canViewReports(), 403);
        $today = CarbonImmutable::now('Asia/Manila');
        $this->startDate = $this->appliedStart = $today->startOfMonth()->toDateString();
        $this->endDate = $this->appliedEnd = $today->toDateString();
    }

    public function applyPeriod(): void
    {
        $this->validate(['period' => 'required|in:month,last_month,year,custom']);
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        if ($this->period === 'custom') {
            $this->validate(['startDate' => 'required|date_format:Y-m-d|before_or_equal:endDate', 'endDate' => 'required|date_format:Y-m-d']);
            $start = CarbonImmutable::parse($this->startDate, 'Asia/Manila');
            $end = CarbonImmutable::parse($this->endDate, 'Asia/Manila');
            if ($end->greaterThan($today)) {
                $this->addError('endDate', 'The end date cannot be in the future.');

                return;
            }
            if ($start->diffInDays($end) > 1825) {
                $this->addError('endDate', 'Choose a range of no more than five years.');

                return;
            }
        } else {
            $start = match ($this->period) {
                'last_month' => $today->subMonthNoOverflow()->startOfMonth(),
                'year' => $today->startOfYear(),
                default => $today->startOfMonth(),
            };
            $end = $this->period === 'last_month' ? $start->endOfMonth() : $today;
        }
        $this->resetValidation();
        $this->startDate = $this->appliedStart = $start->toDateString();
        $this->endDate = $this->appliedEnd = $end->toDateString();
        $this->appliedPeriod = $this->period;
    }

    /** Inclusive local dates; shorter comparison months are capped at their last day. */
    public static function previousRange(string $period, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($period === 'month') {
            $previousStart = $start->subMonthNoOverflow()->startOfMonth();

            return [$previousStart, $previousStart->day(min($end->day, $previousStart->daysInMonth))];
        }
        if ($period === 'last_month') {
            $previousStart = $start->subMonthNoOverflow()->startOfMonth();

            return [$previousStart, $previousStart->endOfMonth()];
        }
        if ($period === 'year') {
            return [$start->subYearNoOverflow(), $end->subYearNoOverflow()];
        }
        $days = (int) $start->diffInDays($end) + 1;

        return [$start->subDays($days), $start->subDay()];
    }

    public static function academicBreakdown($rows, array $categories): Collection
    {
        $result = collect($categories)->map(fn ($aliases, $label) => (object) ['label' => $label, 'total' => 0]);
        $lookup = [];
        foreach ($categories as $label => $aliases) {
            foreach (array_merge([$label], $aliases) as $alias) {
                $lookup[mb_strtolower(trim($alias))] = $label;
            }
        }
        foreach ($rows as $row) {
            $label = $lookup[mb_strtolower(trim($row->label))] ?? $row->label;
            if (! $result->has($label)) {
                $result->put($label, (object) ['label' => $label, 'total' => 0]);
            }
            $result->get($label)->total += (int) $row->total;
        }

        return $result->values();
    }

    public static function comparison(int $current, int $previous): string
    {
        if ($previous === 0) {
            return $current === 0 ? 'No activity in either period' : 'No previous activity';
        }
        $change = round(($current - $previous) / $previous * 100, 1);

        return ($change > 0 ? '+' : '').$change.'% vs previous period';
    }

    public function exportExcel(): void
    {
        abort_unless(EmployeeRoleService::canViewReports(), 403);
        ExportSpreadsheet::queueFor(auth()->user(), 'analytics', ['appliedPeriod' => $this->appliedPeriod, 'appliedStart' => $this->appliedStart, 'appliedEnd' => $this->appliedEnd, 'trendProgram' => $this->trendProgram]);
        $this->dispatch('export-queued');
        $this->dispatch('notifications-updated');
        $this->dispatch('toast', message: 'Excel export queued. Track it in notifications.', type: 'success');
    }

    public function exportSheets(): array
    {
        return $this->readQuery()->exportSheets();
    }

    public function render()
    {
        return view('livewire.pages.dashboard.analytics', $this->readQuery()->data());
    }

    private function readQuery(): AnalyticsQuery
    {
        return new AnalyticsQuery(auth()->user(), $this->only(['appliedPeriod', 'appliedStart', 'appliedEnd', 'trendProgram']));
    }
}
