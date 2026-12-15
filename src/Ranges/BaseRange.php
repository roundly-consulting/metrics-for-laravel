<?php

declare(strict_types=1);

namespace RoundlyConsulting\Metrics\Ranges;

use Carbon\CarbonImmutable;
use RoundlyConsulting\Metrics\Support\Timezones;

/**
 * A range resolved on the reporting clock: the per-metric timezone override, else
 * `metrics.timezone`, else the application timezone. The query converts its bounds to the
 * storage clock before binding them.
 */
abstract class BaseRange implements Range
{
    protected bool $previous = false;

    protected ?string $timezone = null;

    /**
     * The moment "now" means, when a calculation pinned one.
     */
    protected ?CarbonImmutable $at = null;

    public function previous(): Range
    {
        $instance = clone $this;
        $instance->previous = true;

        return $instance;
    }

    /**
     * Resolve this range in an explicit timezone, overriding the configured one.
     */
    public function usingTimezone(?string $timezone): Range
    {
        $instance = clone $this;
        $instance->timezone = $timezone;

        return $instance;
    }

    /**
     * Resolve this range against `$now` instead of reading the clock on every call, so one
     * calculation's filter, buckets and axis agree on the window. `null` reads the clock.
     */
    public function at(?CarbonImmutable $now): static
    {
        $instance = clone $this;
        $instance->at = $now;

        return $instance;
    }

    /**
     * The zone this range is resolved in.
     */
    protected function timezoneName(): string
    {
        return Timezones::reporting($this->timezone);
    }

    /**
     * The current moment on the reporting clock.
     */
    protected function now(): CarbonImmutable
    {
        return $this->at?->setTimezone($this->timezoneName()) ?? CarbonImmutable::now($this->timezoneName());
    }
}
