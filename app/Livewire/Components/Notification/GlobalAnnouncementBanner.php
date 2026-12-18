<?php

namespace App\Livewire\Components\Notification;

use App\Queries\AnnouncementQuery;
use Livewire\Component;

class GlobalAnnouncementBanner extends Component
{
    public $announcements = [];

    public $dismissed = [];

    public function mount()
    {
        $this->loadAnnouncements();
    }

    public function loadAnnouncements(): void
    {
        $this->announcements = app(AnnouncementQuery::class)->active();
    }

    public function dismiss($id)
    {
        $this->dismissed[] = $id;
        session()->put('dismissed_announcements', $this->dismissed);
    }

    public function render()
    {
        return view('livewire.components.notification.global-announcement-banner');
    }
}
