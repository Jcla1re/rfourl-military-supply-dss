<?php

namespace App\Libraries;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Sales & Demand Trends > Projection: how well the projection did on years that are already known. It VALIDATES the
 * projection and never changes it: the projected values come from DemandProjection::month(), the same function the
 * page uses. Read-only (SELECT queries only).
 *
 *  - Historical backtest (holdout): each of the last two complete official years is projected from the years before
 *    it, then compared month by month with what was really sold, and with the "same month last year" benchmark.
 *  - Monte Carlo: for one month, 1,000 possible month totals. Each simulated day draws a random day from all the
 *    calendar days (days with no sales are 0) of that calendar month in the projection's base years. The seed is
 *    fixed per target month, so the same data always gives the same ranges.
 *  - Coverage: in how many backtest months the real total fell inside the 80% range, the 95% range and the lowest to
 *    highest of the base years.
 *
 * "Official" years are the ones that end on or before Settings 'Official history ends'. With that setting empty
 * nothing is validated: the years are never guessed. Sales are the projection's real sales (App\Libraries\RealSales).
 * ABC classes are not validated: today's classes were made from the very sales a backtest would have to predict.
 */
class ProjectionValidation
{
    public const RUNS = 1000;

    public const SEED = 2026;

    /** One item or supplier needs this many units a year, on average, in the base years of every holdout. */
    public const MIN_YEARLY_UNITS = 24;

    public const HOLDOUTS = 2;

    public const RANGE_NAME = '80% range (Monte Carlo, 1,000 runs)';

    public const NO_HISTORY_END = "Set 'Official history ends' in Settings to see the validation.";

    public const NOT_ENOUGH = 'Not enough complete official years yet to validate the projection.';

    public const SUPPLIER_NOTE = "Supplier validation uses each item's current main supplier.";

    public const BIAS_NOTE = 'Bias = the average of actual − projected: above 0 means the projection ran low.';

    public const CSV_HEADER = ['scope', 'holdout', 'months', 'MAE (pcs)', 'WAPE (%)', 'bias (pcs)', 'same month last year MAE (pcs)', 'same month last year WAPE (%)', 'beats same month last year', 'months in 80% range', 'months in 95% range', 'months in lowest-highest of base years'];

    public const CSV_MONTH_HEADER = ['scope', 'month', 'base years', 'projected', 'actual', 'actual - projected', 'same month last year', '80% low', '80% high', '95% low', '95% high', 'lowest of base years', 'highest of base years'];

    // ------------------------------------------------------------------ Monte Carlo (pure)

    /**
     * The simulated range of one month's total.
     *
     * @param array<string, int> $daily 'Y-m-d' => units sold (days with no sales may be missing)
     * @param list<int>          $years the base years the projection used for this month
     *
     * @return array{low80: int, high80: int, low95: int, high95: int, median: int}|null null without a base year
     */
    public static function simulate(array $daily, array $years, int $year, int $month): ?array
    {
        sort($years); // the draw order does not depend on how the years were listed
        $pool = [];
        foreach ($years as $y) {
            $ym = sprintf('%04d-%02d', $y, $month);
            for ($d = 1, $n = RealSales::daysIn($ym); $d <= $n; $d++) {
                $pool[] = (int) ($daily[sprintf('%s-%02d', $ym, $d)] ?? 0);
            }
        }
        if ($pool === []) {
            return null;
        }

        $random = new Randomizer(new Mt19937(self::SEED * 10000 + $year * 100 + $month));
        $days   = RealSales::daysIn(sprintf('%04d-%02d', $year, $month));
        $last   = count($pool) - 1;
        $totals = [];
        for ($run = 0; $run < self::RUNS; $run++) {
            $total = 0;
            for ($d = 0; $d < $days; $d++) {
                $total += $pool[$random->getInt(0, $last)];
            }
            $totals[] = $total;
        }
        sort($totals);
        // Nearest rank: the value that this share of the runs is at or below.
        $at = static fn (float $share): int => $totals[(int) ceil(round($share * self::RUNS, 6)) - 1];

        return [
            'low80'  => $at(0.10),
            'high80' => $at(0.90),
            'low95'  => $at(0.025),
            'high95' => $at(0.975),
            'median' => (int) round(($totals[intdiv(self::RUNS, 2) - 1] + $totals[intdiv(self::RUNS, 2)]) / 2),
        ];
    }

    // ------------------------------------------------------------------ backtest (pure)

    /**
     * The last two calendar years that are completely inside the official history.
     *
     * @return list<int> oldest first; empty when 'Official history ends' is empty
     */
    public static function holdoutYears(?string $historyEnd): array
    {
        if ($historyEnd === null) {
            return [];
        }
        $last = (int) substr($historyEnd, 0, 4) - (substr($historyEnd, 5) === '12-31' ? 0 : 1);

        return range($last - self::HOLDOUTS + 1, $last);
    }

    /** Did the scope sell enough in the 3 years before every holdout year? */
    public static function enoughSales(array $units, array $holdoutYears): bool
    {
        foreach ($holdoutYears as $year) {
            $total = 0;
            for ($y = $year - DemandProjection::YEARS_USED; $y < $year; $y++) {
                $total += array_sum($units[$y] ?? []);
            }
            if ($total / DemandProjection::YEARS_USED < self::MIN_YEARLY_UNITS) {
                return false;
            }
        }

        return $holdoutYears !== [];
    }

    /**
     * The scored months of one holdout year. A month is scored when it is complete, can be projected from earlier
     * years, and the same month one year earlier is complete too (so the benchmark covers the same months).
     *
     * @param callable(int, int): bool $complete DemandProjection::isCompleteMonth() with the shop's facts
     *
     * @return list<array<string, mixed>>
     */
    public static function holdout(array $units, array $daily, callable $complete, int $year): array
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = DemandProjection::month($units, $year, $m, $complete); // reads only years before $year
            if (! $complete($year, $m) || $p['projection'] === null || $p['last_year'] === null) {
                continue;
            }
            $actual   = (int) ($units[$year][$m] ?? 0);
            $range    = self::simulate($daily, $p['years'], $year, $m);
            $months[] = [
                'year'      => $year,
                'month'     => $m,
                'name'      => $p['short'],
                'years'     => array_reverse($p['years']), // oldest first
                'projected' => $p['projection'],
                'actual'    => $actual,
                'error'     => round($actual - $p['projection'], 2),
                'naive'     => $p['last_year'],
                'min'       => $p['min'],
                'max'       => $p['max'],
                'in80'      => $actual >= $range['low80'] && $actual <= $range['high80'],
                'in95'      => $actual >= $range['low95'] && $actual <= $range['high95'],
                'inMinMax'  => $actual >= $p['min'] && $actual <= $p['max'],
            ] + $range;
        }

        return $months;
    }

    /**
     * The measures over some scored months, or null when there are none.
     *
     * @param list<array> $months holdout() rows
     *
     * @return array<string, mixed>|null WAPE is null when nothing was sold in those months
     */
    public static function measures(array $months): ?array
    {
        $n = count($months);
        if ($n === 0) {
            return null;
        }
        $absolute = array_sum(array_map(static fn ($r) => abs($r['actual'] - $r['projected']), $months));
        $naive    = array_sum(array_map(static fn ($r) => abs($r['actual'] - $r['naive']), $months));
        $actual   = array_sum(array_column($months, 'actual'));

        return [
            'months'     => $n,
            'mae'        => $absolute / $n,
            'wape'       => $actual > 0 ? $absolute / $actual * 100 : null,
            'bias'       => array_sum(array_map(static fn ($r) => $r['actual'] - $r['projected'], $months)) / $n,
            'naive_mae'  => $naive / $n,
            'naive_wape' => $actual > 0 ? $naive / $actual * 100 : null,
            // Same months and same actual total, so the smaller total miss is the smaller MAE and WAPE.
            'beats'      => round($absolute, 6) < round($naive, 6),
            'tie'        => round($absolute, 6) === round($naive, 6),
            'in80'       => count(array_filter($months, static fn ($r) => $r['in80'])),
            'in95'       => count(array_filter($months, static fn ($r) => $r['in95'])),
            'inMinMax'   => count(array_filter($months, static fn ($r) => $r['inMinMax'])),
        ];
    }

    /**
     * One scope's validation.
     *
     * @param array{type: string} $scope
     *
     * @return array{status: string, message: string|null, rows: list<array>, months: list<array>, line: string|null, coverage: string}
     *                                                                     status ok | no_history_end | too_few | no_history
     */
    public static function evaluate(array $units, array $daily, callable $complete, ?string $historyEnd, array $scope): array
    {
        $none = static fn (string $status, string $message): array => ['status' => $status, 'message' => $message, 'rows' => [], 'months' => [], 'line' => null, 'coverage' => $message];

        $years = self::holdoutYears($historyEnd);
        if ($years === []) {
            return $none('no_history_end', self::NO_HISTORY_END);
        }
        $type = $scope['type'] ?? 'all';
        if ($type !== 'all' && ! self::enoughSales($units, $years)) {
            $what = ['item' => 'this item', 'supplier' => 'this supplier'][$type] ?? 'these items';

            return $none('too_few', "Too few sales to validate {$what}.");
        }

        $rows   = [];
        $months = [];
        foreach ($years as $year) {
            $scored = self::holdout($units, $daily, $complete, $year);
            if (($measures = self::measures($scored)) !== null) {
                $rows[] = ['label' => (string) $year] + $measures;
                array_push($months, ...$scored);
            }
        }
        if ($months === []) {
            return $none('no_history', self::NOT_ENOUGH);
        }

        $all   = self::measures($months);
        $first = $rows[0]['label'];
        $span  = $first;
        if (count($rows) > 1) {
            $span  = $first . '–' . $rows[count($rows) - 1]['label'];
            $rows[] = ['label' => 'Both'] + $all;
        }

        return [
            'status'   => 'ok',
            'message'  => null,
            'rows'     => $rows,
            'months'   => $months,
            'line'     => self::line($all, $span),
            'coverage' => 'Actual sales fell inside this range in ' . $all['in80'] . ' of ' . $all['months'] . ' past months.',
        ];
    }

    /** The plain-language result. It says what happened, whichever way it went. */
    public static function line(array $all, string $span): string
    {
        $verdict = $all['beats'] ? 'beat' : ($all['tie'] ? 'did the same as' : 'did not beat');
        $wape    = $all['wape'] === null
            ? ''
            : ': its WAPE (monthly misses as a share of actual sales) was ' . self::percent($all['wape']) . ' against ' . self::percent($all['naive_wape']);

        return "In {$span} the projection {$verdict} the “same month last year” benchmark{$wape}. "
            . "Actual sales fell inside the 80% range in {$all['in80']} of {$all['months']} months. "
            . 'Demand is lumpy, so use the projection as a planning guide, not an exact figure.';
    }

    public static function percent(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 1) . '%';
    }

    public static function signed(float $value): string
    {
        $text = number_format(abs($value), 1);

        return round($value, 1) > 0 ? "+{$text}" : (round($value, 1) < 0 ? "-{$text}" : $text);
    }

    // ------------------------------------------------------------------ the database

    /**
     * Real units sold per day for a scope: 'Y-m-d' => units. The same sales as DemandProjection::units().
     *
     * @return array<string, int>
     */
    public static function daily(array $scope, array $real): array
    {
        $builder = db_connect()->table('sales_item si')
            ->select('SUBSTR(st.sale_date, 1, 10) AS d, SUM(si.quantity_sold) AS total', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id');
        RealSales::apply($builder, 'st', $real);
        DemandProjection::scopeFilter($builder, $scope);

        $daily = [];
        foreach ($builder->groupBy('SUBSTR(st.sale_date, 1, 10)', false)->get()->getResultArray() as $row) {
            $daily[(string) $row['d']] = (int) $row['total'];
        }

        return $daily;
    }

    /**
     * Everything the page, the PDF and the CSV show for one scope.
     *
     * @param array{type: string, id: string|null, label: string} $scope
     * @param list<array>                                        $projected DemandProjection::build()'s months: they get a Monte Carlo range
     * @param array|null                                         $real      RealSales::settings() unless given
     *
     * @return array<string, mixed> evaluate() plus scope, ranges (one per projected month, or null) and supplierNote
     */
    public static function build(array $scope, array $projected = [], ?array $real = null, ?array $shop = null): array
    {
        $shop ??= DemandProjection::shop($real);
        $units    = DemandProjection::units($scope, $shop['real']);
        $daily    = self::daily($scope, $shop['real']);
        $complete = static fn (int $y, int $m): bool => DemandProjection::isCompleteMonth($y, $m, $shop['months'], $shop['first'], $shop['last'], $shop['real']);

        $ranges = self::rangesFrom($daily, $projected);

        return self::evaluate($units, $daily, $complete, $shop['real']['end'], $scope) + [
            'scope'        => $scope,
            'ranges'       => $ranges,
            'rangeName'    => self::RANGE_NAME,
            'supplierNote' => in_array($scope['type'], ['supplier', 'none'], true) ? self::SUPPLIER_NOTE : null,
        ];
    }

    /**
     * Only the Monte Carlo ranges of the projected months (what the Projection chart's "Likely range" band shows), without
     * the backtest. The same simulate() as build(), so the numbers are identical.
     *
     * @param list<array> $projected DemandProjection::build()'s months
     *
     * @return list<array|null> one per month: simulate()'s ranges, or null for a month with no projection
     */
    public static function ranges(array $scope, array $projected, ?array $real = null, ?array $shop = null): array
    {
        $shop ??= DemandProjection::shop($real);

        return self::rangesFrom(self::daily($scope, $shop['real']), $projected);
    }

    private static function rangesFrom(array $daily, array $projected): array
    {
        $ranges = [];
        foreach ($projected as $p) {
            $ranges[] = $p['projection'] === null ? null : self::simulate($daily, $p['years'], $p['year'], $p['month']);
        }

        return $ranges;
    }

    // ------------------------------------------------------------------ CSV

    /**
     * The validation CSV for All items followed by every supplier (what `php spark projection:validate` writes): one
     * build() per scope, then csv().
     */
    public static function exportCsv(?array $real = null, ?array $shop = null): string
    {
        $shop ??= DemandProjection::shop($real);
        $scopes = [['type' => 'all', 'id' => null, 'label' => 'All items']];
        foreach (DemandProjection::supplierOptions() as $id => $label) {
            $scopes[] = ['type' => (string) $id === DemandProjection::NONE ? 'none' : 'supplier', 'id' => (string) $id, 'label' => $label];
        }

        return self::csv(array_map(static fn (array $s) => self::build($s, [], $shop['real'], $shop), $scopes));
    }

    /**
     * The validation table(s), then the month-by-month backtest. Text cells go through SupplierTrend::safe().
     *
     * @param list<array> $results build() results, one per scope
     */
    public static function csv(array $results): string
    {
        $out    = fopen('php://temp', 'w+');
        $number = static fn (?float $v): string => $v === null ? '' : number_format($v, 1, '.', '');

        fputcsv($out, self::CSV_HEADER);
        foreach ($results as $r) {
            $scope = SupplierTrend::safe($r['scope']['label']);
            if ($r['status'] !== 'ok') {
                fputcsv($out, [$scope, SupplierTrend::safe($r['message'])]);

                continue;
            }
            foreach ($r['rows'] as $row) {
                fputcsv($out, [
                    $scope, $row['label'], $row['months'], $number($row['mae']), $number($row['wape']), $number($row['bias']),
                    $number($row['naive_mae']), $number($row['naive_wape']), $row['beats'] ? 'yes' : 'no',
                    $row['in80'], $row['in95'], $row['inMinMax'],
                ]);
            }
        }

        fputcsv($out, []);
        fputcsv($out, [self::BIAS_NOTE]);
        if (array_filter($results, static fn ($r) => in_array($r['scope']['type'], ['supplier', 'none'], true)) !== []) {
            fputcsv($out, [self::SUPPLIER_NOTE]);
        }

        fputcsv($out, []);
        fputcsv($out, self::CSV_MONTH_HEADER);
        foreach ($results as $r) {
            foreach ($r['months'] as $m) {
                fputcsv($out, [
                    SupplierTrend::safe($r['scope']['label']), $m['name'], implode(' ', $m['years']), $number($m['projected']), $m['actual'],
                    $number($m['error']), $m['naive'], $m['low80'], $m['high80'], $m['low95'], $m['high95'], $m['min'], $m['max'],
                ]);
            }
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
