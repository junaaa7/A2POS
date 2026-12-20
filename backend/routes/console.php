<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('a2pos:check-expired-licenses')->dailyAt('00:05');
Schedule::command('a2pos:prune-idempotency-keys')->dailyAt('01:00');
Schedule::command('a2pos:prune-registration-otps')->dailyAt('01:30');
