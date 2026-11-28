<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Services\EmployeeRoleService;
use App\Services\VerificationDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VerificationDocumentController extends Controller
{
    public function __invoke(Request $request, Student $student)
    {
        $actor = $request->user();
        abort_unless($actor && ((int) $student->account_id === (int) $actor->id
            || EmployeeRoleService::canEditStudent($actor)), 403);
        $path = $student->verification_document_path;
        abort_unless(app(VerificationDocuments::class)->safePath($path) && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, basename($path), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
