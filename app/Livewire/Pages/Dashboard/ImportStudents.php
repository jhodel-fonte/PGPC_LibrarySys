<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\StudentImport;
use App\Services\EmployeeRoleService;
use App\Services\StudentImportActions;
use App\Services\StudentImportColumns;
use App\Services\UserService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('livewire.layouts.admin', ['title' => 'User Management', 'subpage' => 'Import Students'])]
class ImportStudents extends Component
{
    use WithFileUploads;

    public $spreadsheet;

    #[Locked]
    public ?int $importId = null;

    public array $mapping = [];

    public ?string $message = null;

    public function mount(): void
    {
        abort_unless(EmployeeRoleService::canCreateStudent(), 403);
        $this->importId = app(StudentImportActions::class)->latest(auth()->user())?->id;
        $this->mapping = $this->import()?->mapping ?? [];
    }

    private function import(): ?StudentImport
    {
        return $this->importId ? app(StudentImportActions::class)->find(auth()->user(), $this->importId) : null;
    }

    public function inspect(): void
    {
        $this->validate(['spreadsheet' => 'required|file|max:51200|extensions:csv,xlsx,xls']);
        try {
            $import = app(StudentImportActions::class)->inspect(auth()->user(), $this->spreadsheet);
            $this->importId = $import->id;
            $this->mapping = $import->mapping ?? [];
            $this->message = null;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->message = 'Could not read the spreadsheet. Check the file and try again.';
        }
    }

    public function review(): void
    {
        if (! $this->importId) {
            return;
        }
        $this->message = null;
        app(StudentImportActions::class)->review(auth()->user(), $this->importId, $this->mapping);
    }

    public function start(): void
    {
        if (! $this->importId) {
            return;
        }
        app(StudentImportActions::class)->start(auth()->user(), $this->importId);
    }

    public function cancel(): void
    {
        if (! $this->importId) {
            return;
        }
        app(StudentImportActions::class)->cancel(auth()->user(), $this->importId);
    }

    public function retryInvitation(int $rowId): void
    {
        abort_unless($this->importId, 404);
        app(StudentImportActions::class)->retryInvitation(auth()->user(), $this->importId, $rowId);
    }

    public function downloadErrors()
    {
        abort_unless($this->importId, 404);
        $actor = auth()->user();
        $id = $this->importId;

        return response()->streamDownload(function () use ($actor, $id) {
            $out = fopen('php://output', 'w');
            try {
                app(StudentImportActions::class)->writeErrors($actor, $id, $out);
            } finally {
                fclose($out);
            }
        }, 'student-import-errors.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        $data = app(StudentImportActions::class)->data(auth()->user(), $this->importId);
        $data['rows']->each(fn ($row) => $row->generated_username = UserService::generateDefaultUsername($row->data, 'student'));

        return view('livewire.pages.dashboard.import-students', $data + ['fields' => StudentImportColumns::FIELDS]);
    }
}
