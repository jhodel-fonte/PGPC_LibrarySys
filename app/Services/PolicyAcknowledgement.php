<?php

namespace App\Services;

use App\Models\Account;
use App\Models\SystemSetting;
use Illuminate\Validation\ValidationException;

class PolicyAcknowledgement
{
    private const KEYS = ['terms_require_acknowledgement', 'terms_version', 'terms_updated_at', 'terms_content', 'privacy_require_acknowledgement', 'privacy_version', 'privacy_updated_at', 'privacy_content', 'cookie_require_acknowledgement', 'cookie_version', 'cookie_updated_at', 'cookie_content'];

    public function pending(Account $user): array
    {
        abort_if($user->isDeactivated(), 403);
        $policies = [];
        $settings = SystemSetting::whereIn('setting_key', self::KEYS)->pluck('setting_value', 'setting_key')->toArray();

        // Terms
        $termsRequired = filter_var($settings['terms_require_acknowledgement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $termsVersion = (int) ($settings['terms_version'] ?? 0);
        if ($termsRequired && (int) $user->terms_acknowledged_version < $termsVersion) {
            $policies['terms'] = [
                'title' => 'Terms and Conditions',
                'version' => $termsVersion,
                'updated_at' => $settings['terms_updated_at'] ?? now()->toDateTimeString(),
                'content' => $settings['terms_content'] ?? '',
            ];
        }

        // Privacy
        $privacyRequired = filter_var($settings['privacy_require_acknowledgement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $privacyVersion = (int) ($settings['privacy_version'] ?? 0);
        if ($privacyRequired && (int) $user->privacy_acknowledged_version < $privacyVersion) {
            $policies['privacy'] = [
                'title' => 'Data Privacy Policy',
                'version' => $privacyVersion,
                'updated_at' => $settings['privacy_updated_at'] ?? now()->toDateTimeString(),
                'content' => $settings['privacy_content'] ?? '',
            ];
        }

        // Cookie
        $cookieRequired = filter_var($settings['cookie_require_acknowledgement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $cookieVersion = (int) ($settings['cookie_version'] ?? 0);
        if ($cookieRequired && (int) $user->cookie_acknowledged_version < $cookieVersion) {
            $policies['cookie'] = [
                'title' => 'Cookie Policy',
                'version' => $cookieVersion,
                'updated_at' => $settings['cookie_updated_at'] ?? now()->toDateTimeString(),
                'content' => $settings['cookie_content'] ?? '',
            ];
        }

        return $policies;
    }

    public function acknowledge(Account $actor, array $accepted): void
    {
        AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Policies acknowledged', function () use ($actor, $accepted) {
            $actor = Account::lockForUpdate()->findOrFail($actor->id);
            foreach ($this->pending($actor) as $kind => $policy) {
                if (! ($accepted[$kind] ?? false)) {
                    throw ValidationException::withMessages([$kind.'Acknowledged' => 'You must acknowledge this policy.']);
                }
                $actor->setAttribute($kind.'_acknowledged_version', $policy['version']);
                $actor->setAttribute($kind.'_acknowledged_at', now());
            }
            $actor->save();
        }), 'account.policies.acknowledge');
    }
}
