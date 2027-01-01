<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SyncPlatformAlerts extends Command
{
    protected $signature = 'platform:alerts';

    protected $description = 'Periksa kondisi yang perlu perhatian tim (domain, paket, antrean gagal, kegagalan AI) dan sinkronkan daftar peringatan; yang sudah beres ditutup otomatis.';

    public function handle(): int
    {
        $active = [];
        foreach (DB::table('custom_domains')->join('tenants', 'tenants.id', '=', 'custom_domains.tenant_id')->whereNotNull('custom_domains.expires_on')->where('custom_domains.expires_on', '<=', now()->addDays(14)->toDateString())->get(['custom_domains.domain', 'custom_domains.expires_on', 'tenants.id as tenant_id']) as $d) {
            $expired = $d->expires_on < now()->toDateString();
            $active[] = $this->raise('domain', $expired ? 'danger' : 'warning', $d->tenant_id, 'domain:'.$d->domain, 'Domain '.$d->domain.($expired ? ' sudah kedaluwarsa pada ' : ' kedaluwarsa pada ').$d->expires_on);
        }
        foreach (DB::table('tenants')->whereNull('deleted_at')->where('plan', '!=', 'free')->whereNotNull('plan_expires_at')->where('plan_expires_at', '<=', now()->addDays(7))->get(['id', 'name', 'plan_expires_at']) as $t) {
            $active[] = $this->raise('plan', 'warning', $t->id, 'plan:'.$t->id, 'Paket '.$t->name.' berakhir '.substr((string) $t->plan_expires_at, 0, 10));
        }
        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
            if ($failed > 0) {
                $active[] = $this->raise('queue', $failed >= 10 ? 'danger' : 'warning', null, 'queue:failed', $failed.' pekerjaan antrean gagal dalam 24 jam terakhir');
            }
        }
        foreach (DB::table('data_breach_incidents')->where('status', 'open')->where('notify_deadline_at', '<=', now()->addHours(24))->get(['id', 'title', 'notify_deadline_at']) as $b) {
            $active[] = $this->raise('breach', 'danger', null, 'breach:'.$b->id, 'Insiden "'.$b->title.'" belum diberitahukan; batas '.$b->notify_deadline_at);
        }
        foreach (DB::table('data_subject_requests')->whereIn('status', ['received', 'in_progress'])->where('due_at', '<=', now()->addDays(2))->get(['id', 'requester_name', 'due_at']) as $r) {
            $active[] = $this->raise('pdp', 'warning', null, 'dsr:'.$r->id, 'Permintaan hak data dari '.$r->requester_name.' jatuh tempo '.substr((string) $r->due_at, 0, 10));
        }
        foreach (DB::table('tenants')->whereNotNull('deletion_scheduled_at')->where('deletion_scheduled_at', '<=', now()->addDays(3))->get(['id', 'name', 'deletion_scheduled_at']) as $t) {
            $active[] = $this->raise('purge', 'warning', $t->id, 'purge:'.$t->id, 'Toko '.$t->name.' akan dihapus permanen '.substr((string) $t->deletion_scheduled_at, 0, 10));
        }
        foreach (DB::table('integration_logs')->where('created_at', '>=', now()->subHour())->groupBy('provider')->selectRaw('provider, count(*) as total, sum(case when ok then 0 else 1 end) as failed')->get() as $row) {
            if ($row->total >= 10 && $row->failed / $row->total >= 0.5) {
                $active[] = $this->raise('integration', 'danger', null, 'integration:'.$row->provider, 'Integrasi '.$row->provider.' gagal '.$row->failed.' dari '.$row->total.' panggilan dalam 1 jam terakhir');
            }
        }
        DB::table('integration_logs')->where('created_at', '<', now()->subDays(30))->delete();
        $aiFailed = DB::table('ai_requests')->where('created_at', '>=', now()->subHours(6))->where('status', '!=', 'ok')->count();
        if ($aiFailed >= 10) {
            $active[] = $this->raise('ai', 'warning', null, 'ai:failures', $aiFailed.' permintaan AI gagal dalam 6 jam terakhir');
        }
        DB::table('platform_alerts')->whereNull('resolved_at')->whereNotIn('dedupe_key', $active ?: [''])->update(['resolved_at' => now(), 'updated_at' => now()]);
        $this->info('Peringatan aktif: '.count($active));

        return self::SUCCESS;
    }

    private function raise(string $kind, string $severity, ?string $tenantId, string $key, string $message): string
    {
        $existing = DB::table('platform_alerts')->where('dedupe_key', $key)->first();
        if ($existing) {
            DB::table('platform_alerts')->where('id', $existing->id)->update(['severity' => $severity, 'message' => Str::limit($message, 250, ''), 'resolved_at' => null, 'updated_at' => now()]);
        } else {
            DB::table('platform_alerts')->insert(['id' => (string) Str::uuid(), 'kind' => $kind, 'severity' => $severity, 'tenant_id' => $tenantId, 'message' => Str::limit($message, 250, ''), 'dedupe_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $key;
    }
}
