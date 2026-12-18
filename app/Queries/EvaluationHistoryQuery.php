<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\MlEvaluationRun;
use App\Services\EmployeeRoleService;

class EvaluationHistoryQuery
{
    public function forActor(?Account $actor): array
    {
        abort_unless($actor && ! $actor->isDeactivated() && EmployeeRoleService::canViewReports($actor), 403);

        return [
            'recent' => MlEvaluationRun::latest('evaluated_at')->latest('id')->limit(20)->get(),
            'page' => MlEvaluationRun::latest('evaluated_at')->latest('id')->cursorPaginate(10, ['*'], 'page'),
        ];
    }
}
