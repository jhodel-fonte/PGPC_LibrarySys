<?php

namespace App\Queries;

use App\Models\GlobalAnnouncement;

class AnnouncementQuery
{
    public function active(): array
    {
        $now = now();

        return GlobalAnnouncement::where('status', 'Enabled')
            ->where(function ($query) use ($now) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            })
            ->orderByDesc('id')->limit(100)->get()
            ->toArray();
    }
}
