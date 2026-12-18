<?php

namespace App\Services;

use App\Models\Account;
use App\Queries\AnalyticsQuery;
use App\Queries\CatalogListQuery;
use App\Queries\StudentListQuery;

class ExportSheets
{
    /** Consume iterators in the caller's AuditTrail::forActor scope. */
    public function forActor(Account $actor, string $kind, array $filters): array
    {
        return match ($kind) {
            'catalog' => (new CatalogListQuery($actor, $filters))->exportSheets(),
            'students' => (new StudentListQuery($actor, $filters))->exportSheets(),
            'analytics' => (new AnalyticsQuery($actor, $filters))->exportSheets(),
            default => throw new \DomainException('Unsupported export type.'),
        };
    }
}
