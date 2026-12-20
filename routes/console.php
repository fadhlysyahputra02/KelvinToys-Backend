<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('app:release-expired-holds')->everyMinute();

// Customer tanpa transaksi final > 15 hari dinonaktifkan otomatis,
// sekali sehari dini hari waktu toko (Asia/Jakarta).
Schedule::command('app:deactivate-inactive-customers')
    ->dailyAt('00:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
