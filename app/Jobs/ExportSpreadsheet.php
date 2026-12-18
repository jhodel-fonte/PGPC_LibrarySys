<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Book;
use App\Services\AuditTrail;
use App\Services\EmployeeRoleService;
use App\Services\ExportSheets;
use App\Services\SpreadsheetExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class ExportSpreadsheet implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $userId, public string $notificationId, public string $kind, public array $filters) {}

    public static function allowed(Account $user, string $kind): bool
    {
        if ($user->isDeactivated()) {
            return false;
        }

        return match ($kind) {
            'catalog' => $user->can('viewAny', Book::class),
            'students' => EmployeeRoleService::canViewStudents($user),
            'analytics' => EmployeeRoleService::canViewReports($user),
            default => false,
        };
    }

    public static function queueFor(Account $user, string $kind, array $filters): void
    {
        AuditTrail::forActor($user, function () use ($user, $kind, $filters) {
            abort_unless(self::allowed($user, $kind), 403);
            if (DB::connection(config('queue.connections.database.connection'))->getName() !== DB::connection()->getName()) {
                throw new \LogicException('Export jobs and notifications must use the same database connection.');
            }
            DB::transaction(function () use ($user, $kind, $filters) {
                $id = (string) Str::uuid();
                $user->notifications()->create([
                    'id' => $id,
                    'type' => self::class,
                    'data' => ['title' => 'Excel export queued', 'message' => 'Your '.$kind.' export is waiting for the queue worker.', 'status' => 'queued', 'kind' => $kind],
                ]);
                self::dispatch($user->id, $id, $kind, $filters)->onConnection('database')->beforeCommit();
                AuditTrail::businessEvent('export.queued', $user, ['kind' => $kind, 'notification_id' => $id]);
            });
        }, 'export.queue');
    }

    public function handle(): void
    {
        $user = Account::findOrFail($this->userId);
        $notification = $user->notifications()->whereKey($this->notificationId)->first();
        if (! $notification) {
            return;
        }
        AuditTrail::forActor($user, function () use ($user, $notification) {
            abort_unless(self::allowed($user, $this->kind), 403);
            $claimed = DB::transaction(function () use ($user) {
                $notification = $user->notifications()->whereKey($this->notificationId)->lockForUpdate()->first();
                if (! $notification || ($notification->data['status'] ?? '') !== 'queued') {
                    return false;
                }
                $notification->update(['data' => array_merge($notification->data, ['title' => 'Excel export in progress', 'message' => 'Preparing your '.$this->kind.' spreadsheet.', 'status' => 'running'])]);
                AuditTrail::businessEvent('export.started', $user, ['kind' => $this->kind, 'notification_id' => $this->notificationId]);

                return true;
            });
            if (! $claimed) {
                return;
            }
            $workbook = SpreadsheetExport::workbook(app(ExportSheets::class)->forActor($user, $this->kind, $this->filters));
            $path = 'exports/'.$this->notificationId.'.xlsx';
            try {
                Storage::disk('local')->makeDirectory('exports');
                (new Xlsx($workbook))->save(Storage::disk('local')->path($path));
            } finally {
                SpreadsheetExport::release($workbook);
            }
            $updated = DB::transaction(function () use ($user, $notification) {
                $updated = $user->notifications()->whereKey($this->notificationId)->update(['read_at' => null, 'data' => json_encode(array_merge($notification->data, ['title' => 'Excel export ready', 'message' => 'Your '.$this->kind.' spreadsheet is ready to download.', 'status' => 'completed']))]);
                if ($updated) {
                    AuditTrail::businessEvent('export.completed', $user, ['kind' => $this->kind, 'notification_id' => $this->notificationId]);
                }

                return $updated;
            });
            if (! $updated) {
                Storage::disk('local')->delete($path);
            }
        }, 'export.generate');
    }

    public function failed(?Throwable $exception): void
    {
        $notification = Account::find($this->userId)?->notifications()->whereKey($this->notificationId)->first();
        if (($notification?->data['status'] ?? '') === 'completed') {
            return;
        }
        if ($notification) {
            $notification->update(['read_at' => null, 'data' => array_merge($notification->data, ['title' => 'Excel export failed', 'message' => $exception instanceof \DomainException ? $exception->getMessage() : 'The '.$this->kind.' export could not be completed. Please try again.', 'status' => 'failed'])]);
        }
        Storage::disk('local')->delete('exports/'.$this->notificationId.'.xlsx');
    }
}
