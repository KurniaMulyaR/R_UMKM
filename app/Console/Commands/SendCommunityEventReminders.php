<?php

namespace App\Console\Commands;

use App\Support\InboxNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendCommunityEventReminders extends Command
{
    protected $signature = 'community:event-reminders';

    protected $description = 'Kirim pengingat WhatsApp ke pemilik toko yang stafnya terdaftar di acara komunitas yang mulai dalam 24 jam (sekali per acara).';

    public function handle(): int
    {
        $sent = 0;
        $events = DB::table('community_events')->where('status', 'scheduled')->whereNull('reminder_sent_at')->where('starts_at', '>', now())->where('starts_at', '<=', now()->addDay())->get();
        foreach ($events as $event) {
            $claimed = DB::table('community_events')->where('id', $event->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
            if ($claimed === 0) {
                continue;
            }
            $when = \Illuminate\Support\Carbon::parse($event->starts_at)->format('d M H:i').' WIB';
            foreach (DB::table('community_event_rsvps')->where('event_id', $event->id)->distinct()->pluck('tenant_id') as $tenantId) {
                $setting = DB::table('whatsapp_settings')->where('tenant_id', $tenantId)->first();
                if ($setting) {
                    InboxNotifier::communityEvent($setting, $event->title, $when);
                    $sent++;
                }
            }
        }
        $this->info("Pengingat acara terkirim: {$sent}");

        return self::SUCCESS;
    }
}
