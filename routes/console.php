<?php

use App\Console\Commands\ScheduleProfileRefreshes;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(ScheduleProfileRefreshes::class)
    ->everyMinute()
    ->withoutOverlapping(30)
    ->onOneServer();
