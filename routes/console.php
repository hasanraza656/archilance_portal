<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


Schedule::call(function () {
    app(\App\Console\Commands\CheckHeartBeat::class)->handle();
})->everyMinute();



// Daily digest of tasks with an approaching / overdue due date (each morning at 8am).
// Schedule::call() + Artisan::call() so this runs in-process instead of spawning a
// new OS process/DB connection (see the note on the internee job below for why).
Schedule::call(function () {
    Artisan::call('notify:due-reminders');
})->dailyAt('08:00');

// Meetings: close empty meeting links (so recordings get prepared) every few minutes, and remove recordings kept on the
// call server once they are older than the retention period (30 days) each night.
Schedule::call(function () {
    Artisan::call('calls:sweep');
})->everyFiveMinutes();
Schedule::call(function () {
    Artisan::call('calls:purge-recordings');
})->dailyAt('03:30');

// New month's payroll draft (nothing is approved or paid automatically). Safe to run daily: it
// does nothing when the month already has a live run, and a missed day is caught up the next morning.
Schedule::call(function () {
    Artisan::call('payroll:auto-generate');
})->dailyAt('09:10');

// Notify admins & executives when an employee's probation period end date is reached.
Schedule::call(function () {
    Artisan::call('notify:probation-reminders');
})->dailyAt('08:05');

// Auto-grade internees 0/0 for any working day they didn't work. Runs after
// midnight so "yesterday" is fully elapsed; it also backfills any older gaps.
//
// Uses Schedule::call() + Artisan::call() instead of Schedule::command() on
// purpose: command() shells out to a brand-new `php artisan ...` OS process,
// which has to open its own fresh DB connection from scratch — that's what
// was colliding with this host's max_user_connections cap. call() runs the
// command in-process instead, reusing the connection schedule:run itself
// already has open (same reason CheckHeartBeat above never has this problem).
Schedule::call(function () {
    Artisan::call('internee:auto-zero-grading');
})->dailyAt('01:30');

// One calm digest for chat messages that stayed unread (never an email per message). Does nothing until the
// chat_v2 database update has been applied. Every 5 minutes is plenty: it only emails after 15 minutes unread.
Schedule::call(function () {
    Artisan::call('chat:email-digest');
})->everyFiveMinutes();

// Job chat and task comment emails: one digest of what stayed unread, instead of an email per message.
Schedule::call(function () {
    Artisan::call('thread:email-digest');
})->everyFiveMinutes();

// Switch off the accounts of people whose offboarding day has arrived (soft delete; payroll already follows their
// last working day). Safe to run daily: it does nothing when nobody is due.
Schedule::call(function () {
    Artisan::call('offboarding:process');
})->dailyAt('00:10');

// "Your interview starts soon" reminders for the hiring board. Does nothing until the hiring_interviews database
// update has been applied. The Hiring screen also runs it (at most once a minute) while HR is working.
Schedule::call(function () {
    Artisan::call('hiring:interview-reminders');
})->everyFiveMinutes();

// One email with the problems the desktop tracker noticed on staff computers today. Sends nothing on a quiet day.
// Staff computers upload from 9pm their time; this runs late enough to catch them.
Schedule::call(function () {
    Artisan::call('tracker:error-digest');
})->dailyAt('23:45');

// Connected Google / Outlook calendars: due dates, leave and any interviews planned before someone connected.
Schedule::call(function () {
    Artisan::call('calendar:sync');
})->everyThirtyMinutes();

// Inbox Glance: check connected Upwork inboxes (read-only) and push a silent refresh to the phone when the unread list
// changes, including when a message is read. Does nothing until UPWORK_WIDGET_ENABLED=true.
Schedule::call(function () {
    Artisan::call('upwork-widget:poll');
})->everyMinute();
