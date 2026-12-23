<?php

namespace App\Console\Commands;

use App\Support\AiSummary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateAiSummaries extends Command
{
    protected $signature = 'ai:summaries';

    protected $description = 'Buat ringkasan otomatis harian (setelah 21.00) dan mingguan (Senin setelah 07.00) untuk toko yang mengaktifkannya, dan kirim ke email bila diisi.';

    public function handle(): int
    {
        $created = 0;
        $tenantIds = DB::table('ai_settings')->where(fn ($query) => $query->where('summary_daily', true)->orWhere('summary_weekly', true))->pluck('tenant_id');
        foreach (DB::table('tenants')->whereIn('id', $tenantIds)->where('status', 'active')->whereNull('deleted_at')->get() as $tenant) {
            try {
                $created += AiSummary::runFor($tenant);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info("Ringkasan dibuat: {$created}");

        return self::SUCCESS;
    }
}
