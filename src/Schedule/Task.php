<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Fluent scheduled task definition returned by `Schedule::call()` and `Schedule::job()`.
 */
final class Task
{
    public string $expression = '* * * * *';
    public string $name;
    public string $description = '';
    public ?string $timezone = null;
    public bool $preventOverlap = false;
    public bool $oneServer = false;
    public int $overlapTtl = 600;

    /** @var list<Closure(): bool> */
    private array $filters = [];

    /** @var list<Closure(): bool> */
    private array $rejects = [];

    /** @var Closure(): mixed */
    private readonly Closure $callback;

    public function __construct(callable $callback, string $name)
    {
        $this->callback = Closure::fromCallable($callback);
        $this->name = $name;
    }

    public function name(string $name): self
    {
        $this->name = trim($name);
        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function cron(string $expression): self
    {
        // Validate immediately so typos fail fast during boot
        $this->expression = (new CronExpression($expression))->expression;
        return $this;
    }

    public function everyMinute(): self { return $this->cron('* * * * *'); }
    public function everyFiveMinutes(): self { return $this->cron('*/5 * * * *'); }
    public function everyTenMinutes(): self { return $this->cron('*/10 * * * *'); }
    public function everyFifteenMinutes(): self { return $this->cron('*/15 * * * *'); }
    public function everyThirtyMinutes(): self { return $this->cron('*/30 * * * *'); }
    public function hourly(): self { return $this->cron('0 * * * *'); }
    public function hourlyAt(int $minute): self { return $this->cron("{$minute} * * * *"); }
    public function daily(): self { return $this->cron('0 0 * * *'); }

    public function dailyAt(string $time): self
    {
        [$h, $m] = self::parseHm($time);
        return $this->cron("{$m} {$h} * * *");
    }

    public function weekly(): self { return $this->cron('0 0 * * 0'); }

    public function weeklyOn(int $dayOfWeek, string $time = '00:00'): self
    {
        [$h, $m] = self::parseHm($time);
        return $this->cron("{$m} {$h} * * {$dayOfWeek}");
    }

    public function monthly(): self { return $this->cron('0 0 1 * *'); }

    public function monthlyOn(int $dayOfMonth = 1, string $time = '00:00'): self
    {
        [$h, $m] = self::parseHm($time);
        return $this->cron("{$m} {$h} {$dayOfMonth} * *");
    }

    public function weekdays(): self
    {
        return $this->spliceField(4, '1-5');
    }

    public function weekends(): self
    {
        return $this->spliceField(4, '0,6');
    }

    public function timezone(string $tz): self
    {
        new DateTimeZone($tz); // validates timezone
        $this->timezone = $tz;
        return $this;
    }

    /** @param callable(): bool $condition */
    public function when(callable $condition): self
    {
        $this->filters[] = Closure::fromCallable($condition);
        return $this;
    }

    /** @param callable(): bool $condition */
    public function skip(callable $condition): self
    {
        $this->rejects[] = Closure::fromCallable($condition);
        return $this;
    }

    /**
     * Skips a run while the previous one is still going. The lock is held for as long as the task runs and
     * is freed by the OS if the process dies, so `$ttlSeconds` no longer matters; it is kept so existing
     * calls still work.
     */
    public function withoutOverlapping(int $ttlSeconds = 600): self
    {
        $this->preventOverlap = true;
        $this->overlapTtl = max(5, $ttlSeconds);
        return $this;
    }

    /**
     * Runs on one server only, when several run the scheduler: the first to claim the minute in the cache. The
     * servers must share the cache (`Cache::useRedis(...)`) and give the task the same name.
     */
    public function onOneServer(): self
    {
        $this->oneServer = true;
        return $this;
    }

    public function isDue(?DateTimeInterface $at = null): bool
    {
        $dt = $this->inTimezone($at);
        if (!(new CronExpression($this->expression))->isDue($dt)) {
            return false;
        }
        foreach ($this->filters as $f) {
            if (!$f()) {
                return false;
            }
        }
        foreach ($this->rejects as $r) {
            if ($r()) {
                return false;
            }
        }
        return true;
    }

    public function nextRunDate(?DateTimeInterface $from = null): DateTimeImmutable
    {
        return (new CronExpression($this->expression))->nextRunDate($this->inTimezone($from));
    }

    public function execute(): mixed
    {
        return ($this->callback)();
    }

    private function inTimezone(?DateTimeInterface $at): DateTimeImmutable
    {
        $dt = $at !== null ? DateTimeImmutable::createFromInterface($at) : new DateTimeImmutable('now');
        if ($this->timezone !== null) {
            return $dt->setTimezone(new DateTimeZone($this->timezone));
        }
        return $dt;
    }

    private function spliceField(int $idx, string $val): self
    {
        $parts = preg_split('/\s+/', $this->expression) ?: ['*', '*', '*', '*', '*'];
        $parts[$idx] = $val;
        return $this->cron(implode(' ', $parts));
    }

    /** @return array{0: int, 1: int} */
    private static function parseHm(string $time): array
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) !== 1) {
            throw new InvalidArgumentException("Invalid HH:MM time '{$time}'");
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            throw new InvalidArgumentException("Time '{$time}' out of bounds");
        }
        return [$h, $min];
    }
}
