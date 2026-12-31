<?php

namespace App\Console\Commands;

use App\Support\PlatformAudit;
use App\Support\TenantDataExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeScheduledTenants extends Command
{
    protected $signature = 'tenants:purge';

    protected $description = 'Hapus permanen toko yang masa tunggu penghapusannya sudah lewat.';

    public function handle(): int
    {
        $purged = 0;
        foreach (DB::table('tenants')->whereNotNull('deletion_scheduled_at')->where('deletion_scheduled_at', '<=', now())->get(['id', 'name']) as $tenant) {
            TenantDataExport::purge($tenant->id);
            PlatformAudit::record('platform.tenant_purged', null, ['tenant_id' => $tenant->id, 'name' => $tenant->name]);
            $purged++;
        }
        $this->info("Toko dihapus permanen: {$purged}");

        return self::SUCCESS;
    }
}
