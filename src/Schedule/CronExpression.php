<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Zero-dependency 5-field cron expression parser and evaluator (`min hour dom month dow`).
 *
 * Supports `*`, `* / n`, ranges (`1-5`), stepped ranges (`0-30/5`), comma lists (`1,15`),
 * Sunday as `0` or `7`, and standard aliases (`@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`).
 */
final class CronExpression
{
    private const ALIASES = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
        '@every_minute' => '* * * * *',
    ];

    public readonly string $expression;

    /** @var array<int, true> */
    private readonly array $minutes;
    /** @var array<int, true> */
    private readonly array $hours;
    /** @var array<int, true> */
    private readonly array $days;
    /** @var array<int, true> */
    private readonly array $months;
    /** @var array<int, true> */
    private readonly array $weekdays;

    public function __construct(string $expression)
    {
        $clean = trim($expression);
        $lower = strtolower($clean);
        if (isset(self::ALIASES[$lower])) {
            $clean = self::ALIASES[$lower];
        }
        $parts = preg_split('/\s+/', $clean);
        if (!is_array($parts) || count($parts) !== 5) {
            throw new InvalidArgumentException("Invalid cron expression '{$expression}': expected 5 fields (min hour dom month dow)");
        }
        $this->expression = implode(' ', $parts);
        $this->minutes = self::parseField($parts[0], 0, 59, 'minute');
        $this->hours = self::parseField($parts[1], 0, 23, 'hour');
        $this->days = self::parseField($parts[2], 1, 31, 'day-of-month');
        $this->months = self::parseField($parts[3], 1, 12, 'month');
        $dow = self::parseField($parts[4], 0, 7, 'day-of-week');
        if (isset($dow[7])) {
            $dow[0] = true;
            unset($dow[7]);
        }
        $this->weekdays = $dow;
    }

    public function isDue(?DateTimeInterface $at = null): bool
    {
        $dt = $at ?? new DateTimeImmutable('now');
        return isset($this->minutes[(int) $dt->format('i')])
            && isset($this->hours[(int) $dt->format('G')])
            && isset($this->days[(int) $dt->format('j')])
            && isset($this->months[(int) $dt->format('n')])
            && isset($this->weekdays[(int) $dt->format('w')]);
    }

    /** Computes the next matching DateTimeImmutable strictly after `$from` (minute precision). */
    public function nextRunDate(?DateTimeInterface $from = null): DateTimeImmutable
    {
        $base = $from !== null ? DateTimeImmutable::createFromInterface($from) : new DateTimeImmutable('now');
        // Advance to start of next whole minute
        $cur = $base->setTime((int) $base->format('H'), (int) $base->format('i'), 0)->add(new DateInterval('PT1M'));
        $limit = $cur->add(new DateInterval('P4Y'));

        while ($cur <= $limit) {
            if (!isset($this->months[(int) $cur->format('n')])) {
                $cur = $cur->modify('first day of next month')->setTime(0, 0, 0);
                continue;
            }
            if (!isset($this->days[(int) $cur->format('j')]) || !isset($this->weekdays[(int) $cur->format('w')])) {
                $cur = $cur->add(new DateInterval('P1D'))->setTime(0, 0, 0);
                continue;
            }
            if (!isset($this->hours[(int) $cur->format('G')])) {
                $cur = $cur->add(new DateInterval('PT1H'));
                $cur = $cur->setTime((int) $cur->format('H'), 0, 0);
                continue;
            }
            if (isset($this->minutes[(int) $cur->format('i')])) {
                return $cur;
            }
            $cur = $cur->add(new DateInterval('PT1M'));
        }

        throw new InvalidArgumentException("Cron expression '{$this->expression}' has no run date within 4 years");
    }

    /** @return array<int, true> */
    private static function parseField(string $field, int $min, int $max, string $label): array
    {
        $out = [];
        foreach (explode(',', trim($field)) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                throw new InvalidArgumentException("Empty {$label} segment in cron field '{$field}'");
            }
            $step = 1;
            if (str_contains($segment, '/')) {
                $stepParts = explode('/', $segment, 2);
                $segment = $stepParts[0];
                if (!ctype_digit($stepParts[1]) || (int) $stepParts[1] < 1) {
                    throw new InvalidArgumentException("Invalid step '{$stepParts[1]}' in {$label} field");
                }
                $step = (int) $stepParts[1];
            }

            if ($segment === '*') {
                $start = $min;
                $end = $max;
            } elseif (str_contains($segment, '-')) {
                $rangeParts = explode('-', $segment, 2);
                if (!ctype_digit($rangeParts[0]) || !ctype_digit($rangeParts[1])) {
                    throw new InvalidArgumentException("Invalid range '{$segment}' in {$label} field");
                }
                $start = (int) $rangeParts[0];
                $end = (int) $rangeParts[1];
                if ($start < $min || $end > $max || $start > $end) {
                    throw new InvalidArgumentException("Out-of-bounds range '{$segment}' for {$label} ({$min}-{$max})");
                }
            } else {
                if (!ctype_digit($segment)) {
                    throw new InvalidArgumentException("Invalid token '{$segment}' in {$label} field");
                }
                $val = (int) $segment;
                if ($val < $min || $val > $max) {
                    throw new InvalidArgumentException("Value {$val} out of range for {$label} ({$min}-{$max})");
                }
                $start = $val;
                $end = str_contains($field, '/') && $step > 1 ? $max : $val;
            }

            for ($v = $start; $v <= $end; $v += $step) {
                $out[$v] = true;
            }
        }
        return $out;
    }
}
