<?php

namespace App\Services;

use App\Models\Account;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Validator;

class LibrarySettingsEditor
{
    public const KEYS = [
        'loan_limit' => 'library_config.max_loan_limit', 'loan_period' => 'library_config.loan_period',
        'pickup_days' => 'reservation.max_pickup_days', 'auto_approve' => 'reservation.auto_approve',
        'approval_delay' => 'reservation.auto_approve_delay_minutes', 'reminder_days' => 'notifications.due_reminder_days',
    ];

    public function save(Account $actor, array $values): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $values) {
            abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canManageSettings($actor), 403);
            $values = array_intersect_key($values, self::KEYS);
            $validated = Validator::make(['values' => $values], [
                'values.loan_limit' => 'sometimes|required|integer|min:1|max:50',
                'values.loan_period' => 'sometimes|required|integer|min:1|max:365',
                'values.pickup_days' => 'sometimes|required|integer|min:1|max:365',
                'values.auto_approve' => 'sometimes|required|boolean',
                'values.approval_delay' => 'sometimes|required|integer|min:0|max:10080',
                'values.reminder_days' => 'sometimes|required|integer|min:1|max:365',
            ])->validate()['values'];
            AuditTrail::transaction('System settings changed', function () use ($validated) {
                foreach ($validated as $field => $value) {
                    SystemSetting::updateOrCreate(['setting_key' => self::KEYS[$field]], [
                        'setting_value' => $field === 'auto_approve' ? ($value ? '1' : '0') : (string) $value,
                        'setting_type' => $field === 'auto_approve' ? 'boolean' : 'integer', 'is_critical' => false,
                    ]);
                }
            });
        }, 'settings.update');
    }

    public function reset(Account $actor, string $field): void
    {
        AuditTrail::forActor($actor, function () use ($actor, $field) {
            abort_unless(! $actor->isDeactivated() && EmployeeRoleService::canManageSettings($actor), 403);
            abort_unless(isset(self::KEYS[$field]), 404);
            AuditTrail::transaction('System setting reset', fn () => SystemSetting::where('setting_key', self::KEYS[$field])->get()->each->delete());
        }, 'settings.reset');
    }
}
