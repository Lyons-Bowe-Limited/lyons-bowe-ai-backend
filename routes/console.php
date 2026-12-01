<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Recover committed assignment emails if the original queue dispatch was unavailable.
Schedule::command('staff:dispatch-assignment-emails')
    ->everyMinute()->withoutOverlapping();
