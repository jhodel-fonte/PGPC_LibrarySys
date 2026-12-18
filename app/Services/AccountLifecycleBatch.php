<?php

namespace App\Services;

use App\Models\Account;
use App\Queries\AccountProfiles;
use Illuminate\Support\Facades\Validator;

class AccountLifecycleBatch
{
    public function apply(Account $actor, array $ids, string $kind, bool $restore = false): array
    {
        return AuditTrail::forActor($actor, function () use ($actor, $ids, $kind, $restore) {
            Validator::make(compact('ids', 'kind'), ['ids' => 'required|array|max:100', 'ids.*' => 'integer|min:1|distinct', 'kind' => 'required|in:student,librarian'])->validate();
            sort($ids, SORT_NUMERIC);
            $completed = [];
            foreach ($ids as $id) {
                $account = app(AccountProfiles::class)->lifecycle($actor, (int) $id, $kind, $restore ? 'restore' : 'delete');
                if (! $account || (int) $actor->id === (int) $account->id) {
                    continue;
                }
                if ($restore && ! $account->trashed() && ! $account->{$kind}?->trashed()) {
                    continue;
                }
                try {
                    if ($restore) {
                        app(AccountManagement::class)->restore($actor, (int) $id);
                    } else {
                        app(AccountManagement::class)->delete($actor, (int) $id);
                    }
                    $completed[] = (int) $id;
                } catch (\DomainException $exception) {
                    continue;
                }
            }

            return $completed;
        }, $restore ? 'accounts.restore' : 'accounts.delete');
    }
}
