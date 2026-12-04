<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * A range of whole days in the shop's timezone, e.g. "the last 30 days".
 *
 * The database stores UTC. A day in Manila (UTC+8) runs from 16:00 UTC the day
 * before to 16:00 UTC, so every query against a timestamp column uses
 * startUtc()/endUtc(), never the date strings.
 */
final class ReportPeriod
{
    public function __construct(
        public readonly CarbonImmutable $from, // first day, 00:00 local
        public readonly CarbonImmutable $to,   // last day, 00:00 local
    ) {}

    /** The last $days days, today included. */
    public static function lastDays(int $days): self
    {
        $today = self::today();

        return new self($today->subDays($days - 1), $today);
    }

    /** The same number of days, just before this one: for "vs previous 30 days". */
    public function previous(): self
    {
        $days = $this->days();

        return new self($this->from->subDays($days), $this->from->subDay());
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    public static function timezone(): string
    {
        return config('stockpulse.timezone');
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** First moment of the period, in UTC: compare with placed_at, created_at. */
    public function startUtc(): CarbonImmutable
    {
        return $this->from->utc();
    }

    /** First moment AFTER the period, in UTC (use with <). */
    public function endUtc(): CarbonImmutable
    {
        return $this->to->addDay()->utc();
    }

    /** "2026-11-04" ... for every day, oldest first. */
    public function dates(): Collection
    {
        return collect(CarbonPeriod::create($this->from, $this->to))->map(fn ($day) => $day->toDateString());
    }
}
