<?php

namespace App\Console\Commands;

use App\Support\LoyaltyEngine;
use Illuminate\Console\Command;

class ExpireLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:expire';

    protected $description = 'Hanguskan poin loyalitas yang sudah melewati masa berlaku.';

    public function handle(): int
    {
        $points = LoyaltyEngine::expireDue();
        $this->info('Poin hangus: '.$points);

        return self::SUCCESS;
    }
}
