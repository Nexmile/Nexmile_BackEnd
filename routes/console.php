<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Close out orders nobody paid for, releasing any Food Rescue portions they
 * were holding. Every five minutes, so a customer who abandons a payment does
 * not keep the last portion out of circulation for long.
 *
 * Needs `* * * * * cd /var/www/nexmile && php artisan schedule:run >> /dev/null 2>&1`
 * in the server's crontab — see docs/PAYMENTS.md.
 */
Schedule::command('nexmile:expire-unpaid')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Uninstalled apps whose tokens FCM still accepts. Each one is a wasted
 * request on every send, so they are swept weekly rather than left to grow.
 */
Schedule::command('nexmile:prune-devices')->weeklyOn(1, '03:30');

/*
 * Launch offers whose end date has arrived. Tidying only — orders are priced
 * from the dates, so the right rate is charged on the right morning whether or
 * not this runs. It exists so the admin page stops advertising a change that
 * already happened.
 */
Schedule::command('nexmile:apply-commission-changes')->dailyAt('00:15');

/*
 * Rider location trails past their retention period.
 *
 * Not housekeeping. A trail is personal data about somebody's working day,
 * and `tracking.history.retention_days` is only a commitment while something
 * enforces it — without this line the table keeps every position every rider
 * has ever reported, which is a promise quietly broken by inaction.
 *
 * At 03:50, after the device sweep and before the morning.
 */
Schedule::command('nexmile:prune-location-history')
    ->dailyAt('03:50')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Order chats past their retention period.
 *
 * Same argument as the trails above, about different data. A thread holds a
 * gate code, a floor number and who was home — detail two people needed for
 * twenty minutes, not for years. `chat.retention_days` is a commitment only
 * while something enforces it.
 *
 * At 03:55, right behind the trails: both are the same night's clearing up.
 */
Schedule::command('nexmile:prune-order-chats')
    ->dailyAt('03:55')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Which dishes each restaurant is known for, from the last 30 days of
 * delivered orders. Overnight because the answer barely moves in a day and
 * the GROUP BY is not something to run while kitchens are busy.
 */
Schedule::command('nexmile:mark-bestsellers')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();
