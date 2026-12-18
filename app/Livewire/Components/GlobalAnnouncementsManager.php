<?php

namespace App\Livewire\Admin;

use App\Services\Announcements;
use Livewire\Component;

class GlobalAnnouncementsManager extends Component
{
    public $announcements = [];

    public $activeAnnouncement = [
        'id' => null,
        'status' => 'Enabled',
        'display_style' => 'Information',
        'title' => '',
        'message' => '',
        'starts_at' => '',
        'ends_at' => '',
    ];

    public $isEditing = false;

    public $showForm = false;

    public function mount()
    {
        $this->loadAnnouncements();
    }

    public function loadAnnouncements()
    {
        $this->announcements = app(Announcements::class)->all(auth()->user());
    }

    public function create()
    {
        $this->activeAnnouncement = [
            'id' => null,
            'status' => 'Enabled',
            'display_style' => 'Information',
            'title' => '',
            'message' => '',
            'starts_at' => '',
            'ends_at' => '',
        ];
        $this->isEditing = false;
        $this->showForm = true;
    }

    public function edit($id)
    {
        $announcement = app(Announcements::class)->find(auth()->user(), (int) $id);
        if ($announcement) {
            $this->activeAnnouncement = $announcement->toArray();

            // Format dates for datetime-local input
            if ($this->activeAnnouncement['starts_at']) {
                $this->activeAnnouncement['starts_at'] = date('Y-m-d\TH:i', strtotime($this->activeAnnouncement['starts_at']));
            }
            if ($this->activeAnnouncement['ends_at']) {
                $this->activeAnnouncement['ends_at'] = date('Y-m-d\TH:i', strtotime($this->activeAnnouncement['ends_at']));
            }

            $this->isEditing = true;
            $this->showForm = true;
        }
    }

    public function save()
    {
        $this->validate([
            'activeAnnouncement.title' => 'required|string|max:255',
            'activeAnnouncement.message' => 'required|string',
            'activeAnnouncement.status' => 'required|in:Enabled,Disabled',
            'activeAnnouncement.display_style' => 'required|in:Information,Notice,Warning,Critical',
        ]);

        app(Announcements::class)->save(auth()->user(), $this->activeAnnouncement, (bool) $this->isEditing);
        $this->dispatch('toast', message: $this->isEditing ? 'Announcement updated successfully.' : 'Announcement created successfully.');

        $this->showForm = false;
        $this->loadAnnouncements();
    }

    public function cancel()
    {
        $this->showForm = false;
    }

    public function delete($id)
    {
        app(Announcements::class)->delete(auth()->user(), (int) $id);
        $this->dispatch('toast', message: 'Announcement deleted.');
        $this->loadAnnouncements();
    }

    public function render()
    {
        return view('livewire.admin.global-announcements-manager');
    }
}
