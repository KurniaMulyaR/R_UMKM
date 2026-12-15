<?php

namespace App\Console\Commands;

use App\Mail\InboxDigestMail;
use App\Support\InboxSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendInboxDigest extends Command
{
    protected $signature = 'inbox:digest';

    protected $description = 'Kirim email ringkasan chat yang belum dibaca atau terlambat dibalas ke pemilik usaha yang mengaktifkannya (maksimal sekali per jam).';

    public function handle(): int
    {
        $sent = 0;
        foreach (DB::table('whatsapp_settings')->where('digest_enabled', true)->whereNotNull('digest_email')->get() as $setting) {
            if ($setting->last_digest_at && now()->subMinutes(55)->lessThan($setting->last_digest_at)) {
                continue;
            }
            $counts = InboxSettings::attentionCounts($setting->tenant_id);
            if ($counts['unread'] === 0 && $counts['overdue'] === 0) {
                continue;
            }
            $tenant = DB::table('tenants')->where('id', $setting->tenant_id)->first();
            if (! $tenant) {
                continue;
            }
            Mail::to($setting->digest_email)->send(new InboxDigestMail($tenant->name, $counts['unread'], $counts['overdue'], route('inbox.index')));
            DB::table('whatsapp_settings')->where('id', $setting->id)->update(['last_digest_at' => now()]);
            $sent++;
        }
        $this->info("Ringkasan terkirim: {$sent}");

        return self::SUCCESS;
    }
}
