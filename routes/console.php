<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Schedule
|--------------------------------------------------------------------------
|
| Driven by ONE cron line on the server (deploy/cron/educa-scheduler):
|
|   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
|
| Without it none of this runs, and nothing complains except GET /up, which
| checks the heartbeat ops:check-queue leaves. See docs/deployment-vps.md.
|
*/

// The safety net under the results queue: recompute any exam whose results are
// older than its marks because a job was lost or failed.
Schedule::command('exams:recompute-stale')->everyFiveMinutes()->withoutOverlapping();

// Records the scheduler heartbeat and mails ops on queue incidents / recovery.
Schedule::command('ops:check-queue')->everyFiveMinutes()->withoutOverlapping();

// Keep a month of failed jobs for diagnosis; beyond that they are noise.
Schedule::command('queue:prune-failed', ['--hours' => 720])->daily();
Schedule::command('queue:prune-batches')->daily();

// Class PDFs are regenerated on request; issued cards live on as snapshots.
Schedule::command('reports:prune-batches')->daily();

Schedule::command('materials:prune')->daily();

// Finance print jobs, made again on request (docs/finance.md).
Schedule::command('fees:prune-batches')->daily();

// Fee balance reminders, for schools that switched them on.
Schedule::command('fees:remind')->dailyAt('07:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Email delivery log retention (config elimupass.mail.log_retention_days).
Schedule::command('mail:prune-log')->daily();

// Sessions past their lifetime or idle limit (docs/authentication.md).
Schedule::command('sessions:prune')->daily();

// Subscriptions (docs/billing.md): settle STK payments whose callback never
// came, and email renewal reminders in the morning, Nairobi time.
Schedule::command('billing:reconcile')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('billing:remind')->dailyAt('07:00')->timezone('Africa/Nairobi');
