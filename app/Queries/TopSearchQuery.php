<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\OpacCatalogView;
use App\Models\Student;
use App\Services\EmployeeRoleService;

class TopSearchQuery
{
    public function search(?Account $actor, string $query): array
    {
        $searchTerm = mb_substr(trim($query), 0, 200);
        $books = collect();
        $students = collect();
        $isStaff = ($actor && ! $actor->isDeactivated() && EmployeeRoleService::isStaff($actor));

        // Permissions check: staff requires catalog/user permissions; students can always search OPAC books
        $canViewBooks = $isStaff ? EmployeeRoleService::can(['manage_catalog', 'view_catalog'], $actor) : true;
        $canViewStudents = $isStaff ? EmployeeRoleService::can(['manage_users', 'view_students'], $actor) : false;

        if (mb_strlen($searchTerm) >= 2) {
            if ($canViewBooks) {
                try {
                    $books = OpacCatalogView::query()
                        ->search($searchTerm)
                        ->limit(5)
                        ->get();
                } catch (\Throwable $e) {
                    $books = collect();
                }
            }

            if ($canViewStudents) {
                try {
                    $students = Student::with('account')
                        ->where(function ($q) use ($searchTerm) {
                            $q->where('first_name', 'like', "%{$searchTerm}%")
                                ->orWhere('last_name', 'like', "%{$searchTerm}%")
                                ->orWhere('school_id_number', 'like', "%{$searchTerm}%");
                        })
                        ->limit(3)
                        ->get();
                } catch (\Throwable $e) {
                    $students = collect();
                }
            }
        }

        $routePrefix = EmployeeRoleService::getRoutePrefix($actor);

        return compact('books', 'students', 'isStaff', 'canViewBooks', 'canViewStudents', 'routePrefix');
    }
}
