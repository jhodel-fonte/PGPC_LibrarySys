<?php

declare(strict_types=1);

namespace App\Livewire\Components\Notification;

use App\Services\NotificationInbox;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class NotificationContent extends Component
{
    public function unreadCount(): int
    {
        return (new NotificationInbox(auth()->user()))->unreadCount();
    }

    public function page(?string $cursor = null): array
    {
        return (new NotificationInbox(auth()->user()))->page($cursor);
    }

    public function current(array $ids): array
    {
        return (new NotificationInbox(auth()->user()))->current($ids);
    }

    public function markAsRead(string $id, bool $open = false)
    {
        if (! Auth::check()) {
            return;
        }

        $notification = (new NotificationInbox(auth()->user()))->read($id, $open);

        if ($open && $notification) {
            $data = $notification->data;
            if (! empty($data['reservation_id'])) {
                $prefix = Auth::user()->isAdmin() ? 'admin.' : 'librarian.';

                return $this->redirect(route($prefix.'reservations', ['search' => $data['reservation_id']]), navigate: true);
            }
            $url = $data['action_url'] ?? '';
            if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
                return $this->redirect($url, navigate: true);
            }
            if (filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_HOST) === parse_url(config('app.url'), PHP_URL_HOST)) {
                return redirect()->to($url);
            }
        }
    }

    public function markAllAsRead(): int
    {
        return (new NotificationInbox(auth()->user()))->markAllAsRead();
    }

    public function deleteNotification(string $id): int
    {
        return (new NotificationInbox(auth()->user()))->deleteNotification($id);
    }

    public function render()
    {
        return view('livewire.components.notification.notification-content');
    }
}
