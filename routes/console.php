<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('loyalty:expire')->dailyAt('01:30');
Schedule::command('inbox:digest')->hourly();
Schedule::command('reminders:send')->hourly();
Schedule::command('community:event-reminders')->hourly();
Schedule::command('ai:summaries')->hourlyAt(10);
Schedule::command('spotlight:assess')->monthlyOn(2, '03:00');
Schedule::command('platform:alerts')->hourlyAt(20);
Schedule::command('tenants:purge')->dailyAt('02:30');
