<?php

use App\Console\Commands\WakeSnoozedConversations;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Every minute, because a snooze is set to a wall-clock time and "back at 9am"
 * arriving at 9:15 is a broken promise. The command is cheap when there is
 * nothing due: one indexed query returning no rows.
 *
 * withoutOverlapping because the scheduler container is restarted like any
 * other, and two of them briefly running is not worth a duplicate notification.
 * onOneServer is deliberately *not* set: it needs a shared cache lock, and
 * adding it now would be configuration for a second scheduler that does not
 * exist. It is the line to add when one does.
 */
Schedule::command(WakeSnoozedConversations::class)
    ->everyMinute()
    ->withoutOverlapping();
