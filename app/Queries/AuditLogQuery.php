<?php

namespace App\Queries;

use App\Models\Account;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuditLogQuery
{
    private array $filters;

    public function __construct(private readonly ?Account $caller, array $filters = [])
    {
        abort_unless($caller && $caller->isAdmin() && ! $caller->isDeactivated(), 403);
        $this->filters = array_replace(array_fill_keys(['actor', 'action', 'subject', 'from', 'to', 'category', 'outcome'], ''), array_intersect_key($filters, array_fill_keys(['actor', 'action', 'subject', 'from', 'to', 'category', 'outcome'], true)));
        Validator::make($this->filters, [
            'actor' => 'string|max:255', 'action' => 'string|max:255', 'subject' => 'string|max:255',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'category' => 'nullable|in:business,authentication,security', 'outcome' => 'nullable|in:success,failed,denied',
        ])->validate();
    }

    public function data(): array
    {
        abort_unless($this->caller?->isAdmin(), 403);
        $logs = DB::table('audit_logs as entries')
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('audit_logs as matching')
                    ->where(function ($query) {
                        $query->whereColumn('matching.id', 'entries.id')
                            ->orWhere(function ($query) {
                                $query->whereNotNull('entries.group_id')->whereColumn('matching.group_id', 'entries.group_id');
                            });
                    })
                    ->when($this->filters['actor'] !== '', fn ($q) => $q->where('matching.actor_name', 'like', '%'.$this->filters['actor'].'%'))
                    ->when($this->filters['action'] !== '', fn ($q) => $q->where(fn ($q) => $q->where('matching.action', 'like', '%'.$this->filters['action'].'%')->orWhere('matching.group_action', 'like', '%'.$this->filters['action'].'%')))
                    ->when($this->filters['subject'] !== '', fn ($q) => $q->where(fn ($q) => $q->where('matching.subject_type', 'like', '%'.$this->filters['subject'].'%')->orWhere('matching.subject_id', $this->filters['subject'])->orWhere('matching.context->Book', 'like', '%'.$this->filters['subject'].'%')->orWhere('matching.context->Accession number', 'like', '%'.$this->filters['subject'].'%')))
                    ->when($this->filters['category'] !== '', fn ($q) => $q->where('matching.category', $this->filters['category']))
                    ->when($this->filters['outcome'] !== '', fn ($q) => $q->where('matching.outcome', $this->filters['outcome']))
                    ->when($this->filters['from'] !== '', fn ($q) => $q->where('matching.created_at', '>=', Carbon::parse($this->filters['from'], 'Asia/Manila')->startOfDay()->utc()))
                    ->when($this->filters['to'] !== '', fn ($q) => $q->where('matching.created_at', '<', Carbon::parse($this->filters['to'], 'Asia/Manila')->addDay()->startOfDay()->utc()));
            })
            ->selectRaw('entries.group_id, MIN(entries.id) as first_id, MAX(entries.id) as last_id')
            ->groupBy('entries.group_id')
            ->groupByRaw('CASE WHEN entries.group_id IS NULL THEN entries.id ELSE 0 END')
            ->orderByDesc('last_id')->paginate(25);

        $groups = $logs->getCollection();
        $entries = DB::table('audit_logs')
            ->where(function ($query) use ($groups) {
                $query->whereIn('group_id', $groups->pluck('group_id')->filter()->all())
                    ->orWhereIn('id', $groups->whereNull('group_id')->pluck('first_id')->all());
            })->orderBy('id')->get();
        $logs->setCollection($groups->map(function ($group) use ($entries) {
            $items = $group->group_id ? $entries->where('group_id', $group->group_id) : $entries->where('id', $group->first_id);
            $first = $items->first();
            $context = $items->map(fn ($item) => json_decode($item->context ?? 'null', true) ?: [])->reduce(fn ($carry, $item) => $carry + $item, []);
            $sections = [];
            foreach ($items as $item) {
                $label = Str::headline(str_replace('.', ' ', $item->action)).' - '.$item->subject_type.' #'.$item->subject_id;
                $sections[$label.' (event, log #'.$item->id.')'] = ['Actor' => $item->actor_name, 'Actor ID' => $item->actor_id, 'Category' => $item->category ?? 'business', 'Outcome' => $item->outcome ?? 'success'];
                $itemContext = json_decode($item->context ?? 'null', true);
                if ($itemContext) {
                    $sections[$label.' (details, log #'.$item->id.')'] = $itemContext;
                }
                $sections[$label.' (before, log #'.$item->id.')'] = json_decode($item->old_values ?? 'null', true);
                $sections[$label.' (after, log #'.$item->id.')'] = json_decode($item->new_values ?? 'null', true);
            }
            $time = Carbon::parse($first->created_at, 'UTC')->setTimezone('Asia/Manila')->format('M j, Y g:i:s A');
            $action = $first->group_action ?: Str::headline(str_replace('.', ' ', $first->action));
            $record = $context['Book'] ?? ($first->subject_type ? $first->subject_type.' #'.$first->subject_id : 'Authentication / security');
            $outcome = $items->contains(fn ($item) => ($item->outcome ?? 'success') === 'denied') ? 'denied' : ($items->contains(fn ($item) => ($item->outcome ?? 'success') === 'failed') ? 'failed' : 'success');
            $fields = ['Date and time' => $time.' (Philippine time)', 'Actor' => $first->actor_name, 'Actor ID' => $first->actor_id, 'Action' => $action, 'Category' => $first->category ?? 'business', 'Outcome' => $outcome] + $context;

            return (object) ['time' => $time, 'actor' => $first->actor_name, 'action' => $action, 'record' => $record, 'details' => ['title' => 'Audit entry', 'fields' => array_filter($fields, fn ($value) => $value !== null), 'sections' => $sections]];
        }));

        return compact('logs');
    }
}
