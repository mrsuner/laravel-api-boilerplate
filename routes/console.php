<?php

use App\Models\Otp;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('files:cleanup')
    ->hourly()
    ->when(fn (): bool => (bool) config('boilerplate.files.cleanup.enabled', true));

Schedule::command('audit:prune')
    ->dailyAt('03:00')
    ->when(fn (): bool => (bool) config('boilerplate.audit.prune.enabled', true));

Schedule::call(function (): void {
    Otp::query()->where('expires_at', '<', now()->subDay())->delete();
})->daily()->name('auth-prune-challenges');
