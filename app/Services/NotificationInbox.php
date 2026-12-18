<?php

namespace App\Services;

use App\Jobs\ExportSpreadsheet;
use App\Models\Account;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;

class NotificationInbox
{
    public function __construct(private readonly ?Account $actor) {}

    public function unreadCount(): int
    {
        return ($this->actor !== null && ! $this->actor->isDeactivated()) ? $this->actor->unreadNotifications()->count() : 0;
    }

    public function page(?string $cursor = null): array
    {
        abort_unless(($this->actor !== null && ! $this->actor->isDeactivated()), 401);
        $page = $this->actor->notifications()->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(15, ['*'], 'cursor', $cursor);

        return [
            'items' => $page->getCollection()->map(fn ($item) => $this->notificationData($item))->all(),
            'cursor' => $page->nextCursor()?->encode(),
        ];
    }

    public function current(array $ids): array
    {
        abort_unless(($this->actor !== null && ! $this->actor->isDeactivated()), 401);
        abort_if(count($ids) > 200, 422);

        return $this->actor->notifications()->whereIn('id', $ids)->get()
            ->map(fn ($item) => $this->notificationData($item))->all();
    }

    private function notificationData($notification): array
    {
        $data = $notification->data;

        return [
            'id' => $notification->id,
            'title' => $data['title'] ?? 'Library Alert',
            'message' => $data['message'] ?? '',
            'book_title' => $data['book_title'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'has_action' => ! empty($data['action_url']) || ! empty($data['reservation_id']),
            'action_text' => $data['action_text'] ?? 'View',
            'status' => $data['status'] ?? null,
            'download_url' => $notification->type === ExportSpreadsheet::class && ($data['status'] ?? null) === 'completed' ? route('exports.download', $notification->id) : null,
            'time' => $notification->created_at?->diffForHumans(),
            'unread' => $notification->read_at === null,
        ];
    }

    public function markAllAsRead(): int
    {
        abort_unless(($this->actor !== null && ! $this->actor->isDeactivated()), 401);
        $this->actor->unreadNotifications()->update(['read_at' => now()]);

        return $this->unreadCount();
    }

    public function deleteNotification(string $id): int
    {
        abort_unless(($this->actor !== null && ! $this->actor->isDeactivated()), 401);
        $notification = $this->actor->notifications()->where('id', $id)->first();
        if ($notification?->type === ExportSpreadsheet::class) {
            Storage::disk('local')->delete('exports/'.$notification->id.'.xlsx');
        }
        $notification?->delete();

        return $this->unreadCount();
    }

    public function read(string $id, bool $open): ?DatabaseNotification
    {
        abort_unless($this->actor && ! $this->actor->isDeactivated(), 401);
        $notification = $this->actor->notifications()->where('id', $id)->first();
        if ($open && ! empty($notification?->data['reservation_id'])) {
            abort_unless($this->actor->status_id == 1 && ($this->actor->isAdmin() || ($this->actor->hasRole(['Librarian', 'Head Librarian']) && $this->actor->canManageCirculation())), 403);
        }
        $notification?->markAsRead();

        return $notification;
    }
}
