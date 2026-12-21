<?php

namespace App\Console\Commands;

use App\Support\Spotlight;
use Illuminate\Console\Command;

class AssessSpotlight extends Command
{
    protected $signature = 'spotlight:assess {period? : Periode Y-m, bawaan bulan lalu}';

    protected $description = 'Menilai toko yang ikut Sorotan UMKM Terbaik untuk satu periode';

    public function handle(): int
    {
        $period = (string) ($this->argument('period') ?: Spotlight::defaultPeriod());
        $this->info(Spotlight::run($period).' toko dinilai untuk '.$period.'.');

        return self::SUCCESS;
    }
}
