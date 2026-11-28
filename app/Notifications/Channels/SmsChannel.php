<?php

namespace App\Notifications\Channels;

use App\Notifications\Alerts;
use App\Services\SmsService;

class SmsChannel
{
    public function send(object $notifiable, Alerts $notification): void
    {
        $phone = $notifiable->student?->contact_num ?? $notifiable->contact_num;
        if (! $phone) return;
        $suffix = $notification->bookTitle ? ' ("'.$notification->bookTitle.'")' : '';
        $message = $notification->smsMessage ?? ('PGPC Library: '.$notification->title.$suffix.' - '.strip_tags($notification->message));
        $result = app(SmsService::class)->send($phone, $message);
        if (! $result['success']) throw new \RuntimeException('SMS delivery failed.');
    }
}
