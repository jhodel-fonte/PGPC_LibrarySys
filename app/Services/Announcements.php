<?php

namespace App\Services;

use App\Models\Account;
use App\Models\GlobalAnnouncement;
use Illuminate\Support\Facades\Validator;

class Announcements
{
    private function authorize(Account $actor): void
    {
        abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canManageSettings($actor), 403);
    }

    public function all(Account $actor): array
    {
        $this->authorize($actor);

        return GlobalAnnouncement::orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()->toArray();
    }

    public function find(Account $actor, int $id): ?GlobalAnnouncement
    {
        $this->authorize($actor);

        return GlobalAnnouncement::find($id);
    }

    public function save(Account $actor, array $input, bool $editing): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $input, $editing) {
            $this->authorize($actor);
            $input['starts_at'] = ($input['starts_at'] ?? null) ?: null;
            $input['ends_at'] = ($input['ends_at'] ?? null) ?: null;
            $data = Validator::make(['activeAnnouncement' => $input], [
                'activeAnnouncement.id' => 'nullable|integer|min:1', 'activeAnnouncement.title' => 'required|string|max:255',
                'activeAnnouncement.message' => 'required|string|max:20000', 'activeAnnouncement.status' => 'required|in:Enabled,Disabled',
                'activeAnnouncement.display_style' => 'required|in:Information,Notice,Warning,Critical',
                'activeAnnouncement.starts_at' => 'nullable|date', 'activeAnnouncement.ends_at' => 'nullable|date|after_or_equal:activeAnnouncement.starts_at',
            ])->validate()['activeAnnouncement'];
            $id = $data['id'] ?? null;
            unset($data['id']);
            AuditTrail::transaction('Announcement saved', function () use ($actor, $data, $id, $editing) {
                if ($editing) {
                    GlobalAnnouncement::lockForUpdate()->findOrFail($id)->update($data);
                } else {
                    GlobalAnnouncement::create($data + ['created_by' => $actor->id]);
                }
                AuditTrail::businessEvent($editing ? 'announcement.updated' : 'announcement.created', $actor);
            });
        }, 'announcement.save');
    }

    public function delete(Account $actor, int $id): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $id) {
            $this->authorize($actor);
            AuditTrail::transaction('Announcement deleted', function () use ($actor, $id) {
                GlobalAnnouncement::lockForUpdate()->findOrFail($id)->delete();
                AuditTrail::businessEvent('announcement.deleted', $actor);
            });
        }, 'announcement.delete');
    }
}
