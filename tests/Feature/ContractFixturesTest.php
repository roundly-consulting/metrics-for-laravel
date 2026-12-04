<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RoundlyConsulting\Metrics\Enums\Period;
use RoundlyConsulting\Metrics\Enums\Unit;
use RoundlyConsulting\Metrics\Facades\Metrics;
use RoundlyConsulting\Metrics\Metric;
use RoundlyConsulting\Metrics\Ranges\Custom;
use RoundlyConsulting\Metrics\Ranges\Range;
use RoundlyConsulting\Metrics\Tests\Models\User;
use RoundlyConsulting\Metrics\Traits\PercentageCalculator;

/*
 * The contract fixtures the Rust twin (metrics-for-rust-laravel) copies byte-identical: metric
 * results over fixed datasets (scenarios.json), every range's bounds (ranges.json), the bucket
 * keys (units.json), PHP's rounding (rounding.json) and the option labels (options.json).
 *
 * A scenario is a declarative metric spec both sides build the same way, so the Rust twin runs
 * the very cases this file runs. Results are taken from the JSON response, so keyed maps keep
 * their object shape and order. Run with METRICS_WRITE_CONTRACT=1 to rewrite the fixtures.
 */

function metricsContract(string $name, mixed $value): void
{
    $actual = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('METRICS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/**
 * The datasets the scenarios aggregate: `users` rows with the clock each dataset runs at.
 *
 * @return array<string, array{now: string, rows: list<array{balance: string, type: string, plan: string|null, created_at: string}>}>
 */
function metricsContractDatasets(): array
{
    $row = static fn (string $createdAt, string $balance, string $type, ?string $plan): array => [
        'balance' => $balance, 'type' => $type, 'plan' => $plan, 'created_at' => $createdAt,
    ];

    return [
        // Friday 2023-03-10 10:00 UTC, the clock of the whole PHP suite.
        'base' => ['now' => '2023-03-10 10:00:00', 'rows' => [
            $row('2023-03-10 09:00:00', '100', 'user', 'basic'),
            $row('2023-03-10 01:30:00', '50.5', 'admin', 'pro'),
            $row('2023-03-09 12:00:00', '20', 'user', null),
            $row('2023-03-08 23:59:59', '30.25', 'user', ''),
            $row('2023-03-07 16:20:00', '9', 'free', 'pro'),
            $row('2023-03-06 00:00:00', '10', 'pro', 'basic'),
            $row('2023-03-05 18:00:00', '200', 'pro', 'basic'),
            $row('2023-02-28 10:00:00', '75', 'admin', null),
            $row('2023-02-01 00:00:00', '5', 'user', 'basic'),
            $row('2023-01-01 12:00:00', '12.12345', 'free', ''),
            $row('2022-12-31 23:00:00', '40', 'free', 'pro'),
            $row('2022-11-15 08:15:00', '60', 'user', null),
            $row('2022-03-10 09:59:00', '33.3333', 'admin', 'basic'),
            $row('2021-06-30 14:45:00', '1', 'user', 'Other'),
            $row('2020-12-31 20:00:00', '7', 'free', 'basic'),
        ]],
        // Bratislava leaves CEST (+2) for CET (+1) at 01:00 UTC on 2026-10-25.
        'autumn' => ['now' => '2026-10-27 10:00:00', 'rows' => [
            $row('2026-10-23 22:30:00', '1', 'pro', 'a'),
            $row('2026-10-24 22:30:00', '2', 'free', 'a'),
            $row('2026-10-25 00:30:00', '4', 'pro', 'b'),
            $row('2026-10-25 01:30:00', '8', 'pro', null),
            $row('2026-10-25 22:30:00', '16', 'free', 'b'),
            $row('2026-10-25 23:30:00', '32', 'pro', 'a'),
            $row('2026-10-27 09:15:00', '64', 'free', 'b'),
        ]],
        // Bratislava enters CEST at 01:00 UTC on 2026-03-29: 02:00 local does not exist.
        'spring' => ['now' => '2026-03-30 10:00:00', 'rows' => [
            $row('2026-03-28 23:10:00', '1', 'pro', 'a'),
            $row('2026-03-29 00:40:00', '2', 'pro', 'a'),
            $row('2026-03-29 01:30:00', '4', 'free', 'b'),
            $row('2026-03-29 02:05:00', '8', 'pro', 'b'),
            $row('2026-03-29 18:45:00', '16', 'free', 'a'),
            $row('2026-03-30 09:00:00', '32', 'pro', 'b'),
        ]],
    ];
}

/**
 * The metric specs: what to build and which dataset it runs over.
 *
 * @return list<array<string, mixed>>
 */
function metricsContractScenarios(): array
{
    $value = static fn (string $id, array $spec): array => ['id' => $id, 'dataset' => 'base', 'type' => 'value', ...$spec];
    $progress = static fn (string $id, array $spec): array => ['id' => $id, 'dataset' => 'base', 'type' => 'progress', ...$spec];
    $trend = static fn (string $id, array $spec): array => ['id' => $id, 'dataset' => 'base', 'type' => 'trend', ...$spec];
    $partition = static fn (string $id, array $spec): array => ['id' => $id, 'dataset' => 'base', 'type' => 'partition', ...$spec];

    return [
        $value('value-count-all', ['fn' => 'count', 'envelope' => true]),
        $value('value-sum-all', ['fn' => 'sum', 'column' => 'balance', 'precision' => [2, 'HalfAwayFromZero']]),
        $value('value-average-all', ['fn' => 'average', 'column' => 'balance', 'precision' => [3, 'HalfEven']]),
        $value('value-max-30-days', ['fn' => 'max', 'column' => 'balance', 'range' => '30']),
        $value('value-min-365-days', ['fn' => 'min', 'column' => 'balance', 'range' => '365', 'precision' => [4, 'HalfAwayFromZero']]),
        $value('value-count-today-change', ['fn' => 'count', 'range' => 'TODAY', 'change' => true]),
        $value('value-count-yesterday-change', ['fn' => 'count', 'range' => 'YESTERDAY', 'change' => true, 'precision' => [2, 'HalfAwayFromZero']]),
        $value('value-count-mtd-change', ['fn' => 'count', 'range' => 'MTD', 'change' => true]),
        $value('value-sum-this-month-compare', ['fn' => 'sum', 'column' => 'balance', 'range' => 'THIS_MONTH', 'compare' => ['LAST_YEAR', null, null], 'precision' => [1, 'HalfAwayFromZero']]),
        $value('value-count-custom-change', ['fn' => 'count', 'range' => 'CUSTOM', 'custom' => ['2023-03-06', '2023-03-09'], 'change' => true]),
        $value('value-count-custom-compare', ['fn' => 'count', 'range' => 'CUSTOM', 'custom' => ['2023-03-01 00:00:00', '2023-03-10 23:59:59'], 'compare' => ['CUSTOM', '2023-02-01', '2023-02-28']]),
        $value('value-count-wtd-new-york', ['fn' => 'count', 'range' => 'WTD', 'change' => true, 'timezone' => 'America/New_York']),
        $value('value-sum-ytd-change', ['fn' => 'sum', 'column' => 'balance', 'range' => 'YTD', 'change' => true, 'precision' => [1, 'TowardsZero']]),
        $value('value-count-last-quarter', ['fn' => 'count', 'range' => 'LAST_QUARTER', 'change' => true]),
        $value('value-count-qtd', ['fn' => 'count', 'range' => 'QTD', 'change' => true]),
        $value('value-count-last-week', ['fn' => 'count', 'range' => 'LAST_WEEK', 'change' => true]),
        $value('value-count-this-week', ['fn' => 'count', 'range' => 'THIS_WEEK', 'change' => true]),
        $value('value-count-last-month', ['fn' => 'count', 'range' => 'LAST_MONTH', 'change' => true]),
        $value('value-count-this-year', ['fn' => 'count', 'range' => 'THIS_YEAR', 'change' => true]),
        $value('value-count-14-days', ['fn' => 'count', 'range' => '14', 'change' => true, 'precision' => [2, 'HalfAwayFromZero']]),
        $value('value-sum-90-days-up', ['fn' => 'sum', 'column' => 'balance', 'range' => '90', 'precision' => [0, 'PositiveInfinity']]),
        $value('value-sum-90-days-down', ['fn' => 'sum', 'column' => 'balance', 'range' => '90', 'precision' => [0, 'NegativeInfinity']]),
        $value('value-average-presented', [
            'fn' => 'average', 'column' => 'balance', 'range' => '60', 'precision' => [2, 'HalfAwayFromZero'],
            'name' => 'Average balance', 'description' => 'Mean of every balance', 'prefix' => '$', 'suffix' => ' USD',
            'format' => true, 'envelope' => true,
        ]),
        $progress('progress-count-this-month', ['fn' => 'count', 'range' => 'THIS_MONTH', 'target' => 10, 'change' => true]),
        $progress('progress-sum-year-avoid', ['fn' => 'sum', 'column' => 'balance', 'range' => 'THIS_YEAR', 'target' => 1000, 'avoid' => true, 'precision' => [2, 'HalfAwayFromZero']]),
        $progress('progress-count-zero-target', ['fn' => 'count', 'target' => 0, 'envelope' => true, 'format' => true]),
        $progress('progress-count-yesterday', ['fn' => 'count', 'range' => 'YESTERDAY', 'target' => 3, 'change' => true, 'precision' => [1, 'HalfAwayFromZero']]),
        $trend('trend-count-daily-7', ['fn' => 'count', 'column' => 'id', 'range' => '7', 'unit' => 'DAY']),
        $trend('trend-sum-monthly-365', ['fn' => 'sum', 'column' => 'balance', 'range' => '365', 'unit' => 'MONTH', 'precision' => [2, 'HalfAwayFromZero']]),
        $trend('trend-count-weekly-all', ['fn' => 'count', 'column' => 'id', 'unit' => 'WEEK']),
        $trend('trend-average-yearly-all', ['fn' => 'average', 'column' => 'balance', 'unit' => 'YEAR', 'precision' => [2, 'HalfAwayFromZero']]),
        $trend('trend-count-hourly-today-bratislava', ['fn' => 'count', 'column' => 'id', 'range' => 'TODAY', 'unit' => 'HOUR', 'timezone' => 'Europe/Bratislava']),
        $trend('trend-count-minutely-custom', ['fn' => 'count', 'column' => 'id', 'range' => 'CUSTOM', 'custom' => ['2023-03-10 08:58:00', '2023-03-10 09:01:30'], 'unit' => 'MINUTE']),
        $trend('trend-count-daily-mtd-no-gaps', ['fn' => 'count', 'column' => 'id', 'range' => 'MTD', 'unit' => 'DAY', 'gaps' => false]),
        $trend('trend-count-monthly-series', ['fn' => 'count', 'column' => 'id', 'range' => 'THIS_YEAR', 'unit' => 'MONTH', 'series' => 'type']),
        $trend('trend-average-monthly-plan-series', ['fn' => 'average', 'column' => 'balance', 'range' => '365', 'unit' => 'MONTH', 'series' => 'plan', 'precision' => [2, 'HalfAwayFromZero']]),
        $trend('trend-max-yearly-series-all', ['fn' => 'max', 'column' => 'balance', 'unit' => 'YEAR', 'series' => 'type']),
        $trend('trend-min-weekly-last-month', ['fn' => 'min', 'column' => 'balance', 'range' => 'LAST_MONTH', 'unit' => 'WEEK', 'precision' => [1, 'HalfAwayFromZero']]),
        $trend('trend-count-daily-presented', ['fn' => 'count', 'column' => 'id', 'range' => 'WTD', 'unit' => 'DAY', 'format' => true, 'name' => 'Sign-ups', 'envelope' => true]),
        $trend('trend-count-daily-new-york-all', ['fn' => 'count', 'column' => 'id', 'range' => 'THIS_QUARTER', 'unit' => 'MONTH', 'timezone' => 'America/New_York']),
        $partition('partition-count-type', ['fn' => 'count', 'group' => 'type', 'envelope' => true]),
        $partition('partition-sum-type', ['fn' => 'sum', 'group' => 'type', 'column' => 'balance', 'precision' => [2, 'HalfAwayFromZero']]),
        $partition('partition-count-plan', ['fn' => 'count', 'group' => 'plan']),
        $partition('partition-count-type-limit', ['fn' => 'count', 'group' => 'type', 'limit' => 2]),
        $partition('partition-average-type-limit', ['fn' => 'average', 'group' => 'type', 'column' => 'balance', 'limit' => 1, 'other' => 'Rest', 'precision' => [3, 'HalfAwayFromZero']]),
        $partition('partition-max-plan-limit', ['fn' => 'max', 'group' => 'plan', 'column' => 'balance', 'limit' => 2]),
        $partition('partition-min-type-365', ['fn' => 'min', 'group' => 'type', 'column' => 'balance', 'range' => '365', 'precision' => [2, 'HalfAwayFromZero']]),
        $partition('partition-count-type-labels', ['fn' => 'count', 'group' => 'type', 'limit' => 2, 'labels' => true, 'format' => true, 'envelope' => true]),
        $partition('partition-sum-plan-this-month', ['fn' => 'sum', 'group' => 'plan', 'column' => 'balance', 'range' => 'THIS_MONTH', 'precision' => [2, 'HalfAwayFromZero']]),
        $partition('partition-count-plan-other-group', ['fn' => 'count', 'group' => 'plan', 'limit' => 2, 'other' => 'Other', 'labels' => true]),
        ['id' => 'autumn-daily-custom', 'dataset' => 'autumn', 'type' => 'trend', 'fn' => 'count', 'column' => 'id', 'range' => 'CUSTOM', 'custom' => ['2026-10-24 00:00:00', '2026-10-26 23:59:59'], 'unit' => 'DAY', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'autumn-hourly-custom', 'dataset' => 'autumn', 'type' => 'trend', 'fn' => 'sum', 'column' => 'balance', 'range' => 'CUSTOM', 'custom' => ['2026-10-25 01:00:00', '2026-10-25 04:59:59'], 'unit' => 'HOUR', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'autumn-daily-all', 'dataset' => 'autumn', 'type' => 'trend', 'fn' => 'sum', 'column' => 'balance', 'unit' => 'DAY', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'autumn-series-all', 'dataset' => 'autumn', 'type' => 'trend', 'fn' => 'count', 'column' => 'id', 'unit' => 'DAY', 'series' => 'type', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'autumn-value-yesterday', 'dataset' => 'autumn', 'type' => 'value', 'fn' => 'sum', 'column' => 'balance', 'range' => 'YESTERDAY', 'change' => true, 'timezone' => 'Europe/Bratislava'],
        ['id' => 'autumn-partition-7', 'dataset' => 'autumn', 'type' => 'partition', 'fn' => 'sum', 'group' => 'plan', 'column' => 'balance', 'range' => '7', 'timezone' => 'Asia/Kolkata'],
        ['id' => 'autumn-hourly-kolkata', 'dataset' => 'autumn', 'type' => 'trend', 'fn' => 'count', 'column' => 'id', 'range' => 'CUSTOM', 'custom' => ['2026-10-25 04:00:00', '2026-10-25 08:00:00'], 'unit' => 'HOUR', 'timezone' => 'Asia/Kolkata'],
        ['id' => 'spring-hourly-custom', 'dataset' => 'spring', 'type' => 'trend', 'fn' => 'sum', 'column' => 'balance', 'range' => 'CUSTOM', 'custom' => ['2026-03-29 00:00:00', '2026-03-29 05:59:59'], 'unit' => 'HOUR', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'spring-daily-week', 'dataset' => 'spring', 'type' => 'trend', 'fn' => 'sum', 'column' => 'balance', 'range' => 'LAST_WEEK', 'unit' => 'DAY', 'timezone' => 'Europe/Bratislava'],
        ['id' => 'spring-value-today', 'dataset' => 'spring', 'type' => 'value', 'fn' => 'count', 'range' => 'TODAY', 'change' => true, 'timezone' => 'Europe/Bratislava'],
    ];
}

/**
 * @param  array<string, mixed>  $spec
 */
function metricsContractBuild(array $spec): Metric
{
    $query = User::query();
    $fn = (string) $spec['fn'];
    $column = isset($spec['column']) ? (string) $spec['column'] : null;

    $metric = match ($spec['type']) {
        'value' => Metrics::value()->{$fn}($query, $column),
        'progress' => Metrics::progress()->{$fn}($query, $column),
        'trend' => Metrics::trend()->{$fn}($query, (string) $column),
        'partition' => Metrics::partition()->{$fn}($query, (string) $spec['group'], $column),
        default => throw new LogicException('Unknown metric type.'),
    };

    assert($metric instanceof Metric);

    if (isset($spec['range'])) {
        $custom = is_array($spec['custom'] ?? null) ? $spec['custom'] : [null, null];
        $metric->range((string) $spec['range'], $custom[0], $custom[1]);
    }

    if (isset($spec['timezone'])) {
        $metric->timezone((string) $spec['timezone']);
    }

    if (isset($spec['precision']) && is_array($spec['precision'])) {
        $metric->precision((int) $spec['precision'][0], constant(RoundingMode::class.'::'.$spec['precision'][1]));
    }

    foreach (['name', 'description', 'prefix', 'suffix'] as $text) {
        if (isset($spec[$text])) {
            $metric->{$text}((string) $spec[$text]);
        }
    }

    if (($spec['format'] ?? false) === true) {
        $metric->formatUsing(static fn (float $value): string => sprintf('%.2f', $value));
    }

    if (isset($spec['unit'])) {
        $metric->unit((string) $spec['unit']);
    }

    if (($spec['gaps'] ?? true) === false) {
        $metric->withoutGapFilling();
    }

    if (isset($spec['series'])) {
        $metric->groupBy((string) $spec['series']);
    }

    if (($spec['change'] ?? false) === true) {
        $metric->withChangeAgainstPreviousPeriod();
    }

    if (isset($spec['compare']) && is_array($spec['compare'])) {
        $metric->compareTo((string) $spec['compare'][0], $spec['compare'][1], $spec['compare'][2]);
    }

    if (isset($spec['target'])) {
        $metric->target((float) $spec['target']);
    }

    if (($spec['avoid'] ?? false) === true) {
        $metric->shouldBeAvoided();
    }

    if (isset($spec['limit'])) {
        $metric->limit((int) $spec['limit']);
    }

    if (isset($spec['other'])) {
        $metric->otherLabel((string) $spec['other']);
    }

    if (($spec['labels'] ?? false) === true) {
        $metric->labelUsing(static fn (int|string $key): string => Str::upper((string) $key));
    }

    return $metric;
}

it('matches the scenarios contract fixture', function (): void {
    // Generated on SQLite: another engine may list a grouped trend's series in another order.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The scenarios fixture is the SQLite run.');
    }

    $datasets = metricsContractDatasets();
    $cases = [];

    try {
        foreach (metricsContractScenarios() as $spec) {
            $dataset = $datasets[$spec['dataset']];

            Carbon::setTestNow($dataset['now']);
            User::query()->delete();
            User::query()->insert(array_map(
                static fn (array $row): array => [...$row, 'updated_at' => $row['created_at']],
                $dataset['rows'],
            ));

            $response = json_decode((string) metricsContractBuild($spec)->toResponse(request())->getContent(), false, 512, JSON_THROW_ON_ERROR);
            assert($response instanceof stdClass);

            $cases[] = [
                'spec' => $spec,
                'output' => ($spec['envelope'] ?? false) === true ? $response : $response->result,
            ];
        }
    } finally {
        Carbon::setTestNow('2023-03-10 10:00:00');
    }

    metricsContract('scenarios.json', ['datasets' => $datasets, 'cases' => $cases]);
});

it('matches the ranges contract fixture', function (): void {
    $format = static fn (CarbonImmutable $moment): string => $moment->format('Y-m-d H:i:s.u P');
    $bounds = static fn (Range $range): array => [
        'start' => $format($range->start()),
        'end' => $format($range->end()),
        'previous_start' => $format($range->previous()->start()),
        'previous_end' => $format($range->previous()->end()),
    ];

    $nows = ['2023-03-10 10:00:00', '2024-02-29 23:30:00', '2023-01-01 00:30:00', '2026-03-31 12:00:00', '2026-10-25 01:30:00', '2025-12-31 23:59:59', '2026-05-31 08:00:00'];
    $zones = ['UTC', 'Europe/Bratislava', 'America/New_York', 'Asia/Kolkata'];
    $customs = [
        ['2023-03-01', '2023-03-31'],
        ['2023-03-01 08:30:00', '2023-03-01 17:45:10'],
        ['2026-10-24 00:00:00', '2026-10-26 23:59:59'],
        ['2026-03-29', '2026-03-29'],
        ['2024-02-29T06:00:00', '2024-03-01T05:59:59'],
        ['2023-01-01 00:00:00+02:00', '2023-01-02 00:00:00Z'],
        ['2023-06-15 12:00', '2023-06-15 13:00'],
    ];

    $cases = [];

    try {
        foreach ($nows as $now) {
            Carbon::setTestNow(CarbonImmutable::parse($now, 'UTC'));

            foreach ($zones as $zone) {
                foreach (Period::cases() as $period) {
                    if (in_array($period, [Period::All, Period::Custom], true)) {
                        continue;
                    }

                    $cases[] = ['now' => $now, 'timezone' => $zone, 'period' => $period->value, ...$bounds($period->toRange()->usingTimezone($zone))];
                }
            }
        }

        Carbon::setTestNow(CarbonImmutable::parse('2023-03-10 10:00:00', 'UTC'));

        foreach ($zones as $zone) {
            foreach ($customs as [$start, $end]) {
                $cases[] = ['now' => '2023-03-10 10:00:00', 'timezone' => $zone, 'period' => 'CUSTOM', 'custom' => [$start, $end], ...$bounds((new Custom($start, $end))->usingTimezone($zone))];
            }
        }
    } finally {
        Carbon::setTestNow('2023-03-10 10:00:00');
    }

    metricsContract('ranges.json', ['cases' => $cases]);
});

it('matches the units contract fixture', function (): void {
    $moments = ['2023-01-01 00:00:00', '2022-12-31 23:59:59', '2020-12-31 12:34:56', '2024-12-30 08:00:00', '2023-03-08 17:42:09', '2024-02-29 23:59:59', '2021-01-03 00:00:00', '2026-12-31 23:00:00'];

    $cases = [];

    foreach (Unit::cases() as $unit) {
        foreach ($moments as $moment) {
            $datetime = Carbon::parse($moment, 'UTC');
            $key = $unit->format($datetime);

            $cases[] = [
                'unit' => $unit->value,
                'moment' => $moment,
                'key' => $key,
                'start_of_bucket' => $unit->startOfBucket($datetime->toImmutable())->format('Y-m-d H:i:s.u'),
                'parse_start' => $unit->parse($key)->format('Y-m-d H:i:s.u'),
                'parse_end' => $unit->parse($key, true)->format('Y-m-d H:i:s.u'),
            ];
        }
    }

    metricsContract('units.json', ['cases' => $cases]);
});

it('matches the rounding contract fixture', function (): void {
    $calculator = new class
    {
        use PercentageCalculator;
    };

    $values = [0.285, 1.955, 2.5, -2.5, 3.5, -3.5, 1.45, -1.45, 0.1 + 0.2, 5.055, 1234.5678, -1234.5678, 0.5, -0.5, 15.5, 1.0000000001, 2.675, 0.0, 7.0, 1.0e16, 123456.789, 0.0000049, 99.995];
    $round = [];

    foreach ($values as $value) {
        foreach ([0, 1, 2, 3, -1] as $precision) {
            foreach (RoundingMode::cases() as $mode) {
                $round[] = ['value' => $value, 'precision' => $precision, 'mode' => $mode->name, 'result' => round($value, $precision, $mode)];
            }
        }
    }

    $changes = [];

    foreach ([[10.0, 5.0], [5.0, 10.0], [0.0, 0.0], [5.0, 0.0], [-5.0, 0.0], [-50.0, -100.0], [1.0, 3.0], [2.0, 3.0], [100.0, 7.0]] as [$current, $previous]) {
        foreach ([0, 2] as $precision) {
            $changes[] = ['current' => $current, 'previous' => $previous, 'precision' => $precision, 'result' => $calculator->calculateChangePercentage($current, $previous, $precision)];
        }
    }

    $percentages = [];

    foreach ([[1.0, 3.0], [5.0, 0.0], [0.0, 0.0], [-1.0, 0.0], [150.0, 100.0], [2.0, 3.0]] as [$current, $max]) {
        foreach ([0, 2] as $precision) {
            $percentages[] = ['current' => $current, 'max' => $max, 'precision' => $precision, 'result' => $calculator->calculatePercentage($current, $max, $precision)];
        }
    }

    metricsContract('rounding.json', ['round' => $round, 'change' => $changes, 'percentage' => $percentages]);
});

it('matches the options contract fixture', function (): void {
    metricsContract('options.json', [
        'periods' => (object) Period::toOptions()->all(),
        'units' => (object) Unit::toOptions()->all(),
    ]);
});
