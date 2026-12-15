<?php

namespace App\Support;

class InboxSender
{
    /** Sends a free-form text on whatever channel the conversation lives on and returns the external message id. */
    public static function sendText(object $setting, object $conversation, string $body, string $mode = 'free'): string
    {
        return match ($conversation->channel) {
            'whatsapp' => InboxSettings::client($setting)->sendText($conversation->contact_id, $body),
            'instagram' => InboxSettings::meta($setting)->sendDirect((string) $setting->ig_account_id, $conversation->contact_id, $body, $mode === 'human_agent'),
            'facebook' => InboxSettings::meta($setting)->sendDirect((string) $setting->fb_page_id, $conversation->contact_id, $body, $mode === 'human_agent'),
            'ig_comment' => InboxSettings::meta($setting)->replyToComment($conversation->contact_id, $body, 'instagram'),
            'fb_comment' => InboxSettings::meta($setting)->replyToComment($conversation->contact_id, $body, 'facebook'),
        };
    }
}
