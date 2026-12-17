# Scheduled Tasks (Cron Runner)

`Lyn\Schedule\Schedule` provides a zero-dependency 5-field cron scheduler with fluent intervals, timezone support, `withoutOverlapping()` locking, and direct durable `Queue` job dispatching.

## Register Scheduled Tasks

Register tasks in `bootstrap.php`:

```php
use Lyn\Live\Live;
use Lyn\Schedule\Schedule;

Schedule::call(fn () => Live::prune(3600), 'prune-live')
    ->hourly()
    ->withoutOverlapping()
    ->description('Prune expired live subscription events');

Schedule::job('export_payroll_csv', ['week' => 'previous'], queue: 'default', name: 'weekly-payroll')
    ->weeklyOn(1, '06:00')
    ->timezone('America/New_York')
    ->withoutOverlapping(1800);

Schedule::call(fn () => send_daily_digest(), 'daily-digest')
    ->dailyAt('08:30')
    ->weekdays();
```

## Cron Rules

Expressions follow Vixie cron (the cron in most Linux distributions):

- When both day-of-month and day-of-week are restricted, a day matches if **either** does: `0 0 1 * 1` runs on the 1st of each month and on every Monday. If either field starts with `*`, both must match.
- Daylight-saving changes (in the task's `timezone()`, or PHP's default timezone) only shift fixed-time tasks, those whose minute and hour don't start with `*` (`dailyAt('01:30')`, `weeklyOn(1, '06:00')`):
  - When clocks go back, the repeated hour doesn't run them a second time: a 01:30 task runs once.
  - When clocks go forward, a task whose time was skipped runs in the first minute after the change: a 02:30 task runs at 03:00.
  - Tasks like `everyFiveMinutes()` or `hourly()` follow the real clock: they run in both copies of a repeated hour and not in a skipped one.

## Overlap Locks

`withoutOverlapping()` takes an `flock()` lock on a file in this user's own folder in the system temp directory (`/tmp/lyn-<uid>`, or `Schedule::setLockDir()`) for as long as the task runs. If the process dies, the operating system frees the lock, so a crash never blocks the task; the TTL argument is no longer needed and is ignored.

These locks only work between schedulers on the same host. With several app servers, run `schedule:run` on one of them, or point `Schedule::setLockDir()` at a shared filesystem whose `flock()` works across hosts (many NFS setups don't).

## Running the Scheduler

Add a single system cron entry in production:

```cron
* * * * * cd /var/www/app && php vendor/bin/lyn schedule:run >> /var/log/lyn-schedule.log 2>&1
```

Or run the built-in loop in Docker / local development:

```bash
./bin/lyn schedule:list
./bin/lyn schedule:run
./bin/lyn schedule:work
```
