# Scheduled Tasks (Cron Runner)

`Lyn\Schedule\Schedule` provides a zero-dependency 5-field cron scheduler with fluent intervals, timezone support, atomic `withoutOverlapping()` locking, and direct durable `Queue` job dispatching.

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
