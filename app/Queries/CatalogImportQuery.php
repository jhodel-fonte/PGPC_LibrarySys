<?php

namespace App\Queries;

use App\Models\Account;
use App\Services\CatalogImportActions;
use Illuminate\Support\Facades\DB;

class CatalogImportQuery
{
    public function page(Account $actor, int $id, string $tab, string $search, int $perPage): array
    {
        $catalogImport = app(CatalogImportActions::class)->find($actor, $id);
        $search = mb_substr(trim($search), 0, 200);
        $perPage = max(1, min(100, $perPage));
        $counts = $catalogImport->rows()->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending, SUM(CASE WHEN status = 'imported' THEN 1 ELSE 0 END) as imported, SUM(CASE WHEN status IN ('invalid','failed','skipped') THEN 1 ELSE 0 END) as issues")->first();
        $totalRows = (int) $counts->total;
        $validRows = (int) $counts->pending;
        $importedRows = (int) $counts->imported;
        $issueRows = (int) $counts->issues;
        $progressPercent = $totalRows > 0 ? min(100, (int) round(($importedRows + $issueRows) / $totalRows * 100)) : 0;
        $query = $catalogImport->rows()->orderBy('row_number')->orderBy('id');

        // Tab filter
        if ($tab === 'ready') {
            $query->where('status', 'pending');
        } elseif ($tab === 'imported') {
            $query->where('status', 'imported');
        } elseif ($tab === 'issues') {
            $query->whereIn('status', ['invalid', 'failed', 'skipped']);
        }

        // Search filter
        if (! empty($search)) {
            $term = strtolower(trim($search));
            $isPgsql = DB::getDriverName() === 'pgsql';

            if ($isPgsql) {
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(raw_data::text) LIKE ?', ["%{$term}%"])
                        ->orWhereRaw('LOWER(COALESCE(errors::text, \'\')) LIKE ?', ["%{$term}%"]);
                });
            } else {
                $query->where(function ($q) use ($term) {
                    $q->where('raw_data->title', 'like', "%{$term}%")
                        ->orWhere('raw_data->author', 'like', "%{$term}%")
                        ->orWhere('raw_data->accession_no', 'like', "%{$term}%")
                        ->orWhere('raw_data->isbn', 'like', "%{$term}%");
                });
            }
        }

        $paginatedRows = $query->cursorPaginate($perPage, ['*'], 'page');

        return compact('paginatedRows', 'totalRows', 'validRows', 'importedRows', 'issueRows', 'progressPercent');
    }
}
