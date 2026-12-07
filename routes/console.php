<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// FR-11: log and remove sessions idle for more than 15 minutes (wireframe 15).
Schedule::command('soc:expire-sessions')->everyMinute();

// FR-9: flag cases near (75%) or past their response targets and escalate in-system (Section 3.5.3.2).
Schedule::command('soc:check-targets')->everyMinute();

// FR-16: yesterday's summary each morning, last week's on Monday, and last month's report for each
// active client on the 1st. Each is made once per period, so a repeated run does nothing.
Schedule::command('soc:generate-reports daily')->dailyAt('07:00')->timezone('Asia/Kuala_Lumpur');
Schedule::command('soc:generate-reports weekly')->weeklyOn(1, '07:00')->timezone('Asia/Kuala_Lumpur');
Schedule::command('soc:generate-reports monthly')->monthlyOn(1, '07:00')->timezone('Asia/Kuala_Lumpur');

// NFR-3: keep the newest activity-log hash outside the database, so removed rows are noticed (Plan 6 D-4).
Schedule::command('soc:audit-anchor')->hourly();

// NFR-7: archive, then delete expired alerts. After the 07:00 reports, so they still count last month in full.
Schedule::command('soc:retention')->dailyAt('08:00')->timezone('Asia/Kuala_Lumpur')->withoutOverlapping();

// NFR-10: an encrypted backup every night, the last 14 kept (D-3). Only where a backup key is set (staging).
Schedule::command('soc:backup')->dailyAt('02:00')->timezone('Asia/Kuala_Lumpur')->withoutOverlapping()
    ->when(fn () => filled(config('soc.backup_key')));
