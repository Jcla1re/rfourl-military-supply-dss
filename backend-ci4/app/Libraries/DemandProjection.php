<?php

namespace App\Libraries;

use CodeIgniter\I18n\Time;

/**
 * Sales & Demand Trends > Projection: the expected items sold per month for the next 12 months, from plain averages
 * of what was really sold. A projection, not machine learning or forecasting: nothing is fitted, and every number can
 * be checked by hand from the monthly totals.
 *
 *  - The months: the 12 months starting next month (from RealSales::today(): Time::now() in the app timezone). The current month is projected too (not
 *    drawn): the order suggestions need it for the rest of this month.
 *  - Each target month is the average of the same month over the last 3 complete years before the target month's
 *    own year. The lowest and highest of those years are kept too. (The chart's band is the Monte Carlo range from
 *    App\Libraries\ProjectionValidation, which only reads the projection.)
 *  - Real sales only (App\Libraries\RealSales): not voided, and not in the gap between the official history end and
 *    the start of real use.
 *  - A month does not count when the shop has no real sales in it, when it is before the first or after the last
 *    real sale, when it is partial (the first sale's month unless that sale was on the 1st, the last sale's month
 *    unless that sale was on its last day), or when RealSales leaves it out (gap / partial end or start month).
 *  - The scope is all items, one item, or one supplier (the items whose main supplier is X, products.supplier_id).
 *    Whether a month counts is always decided by the shop's real sales, so a month an item did not sell in is a real
 *    0. Because of that, a supplier's projection is exactly the sum of its items' projections.
 */
class DemandProjection
{
    public const YEARS_USED = 3;

    public const MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public const METHOD = 'Each month is the average of the same month in the last 3 complete years that have real sales for it '
        . '(partial months, months with no recorded sales and test-sale months are left out).';

    public const SERIES_NAME = 'Projection (average of past years)';

    public const LAST_YEAR_NAME = 'Same month last year';

    /** scope type 'none': the items with no main supplier (SupplierTrend's key). */
    public const NONE = SupplierTrend::NONE_KEY;

    public static function monthName(int $month): string
    {
        return date('F', mktime(0, 0, 0, $month, 1, 2000));
    }

    // ------------------------------------------------------------------ the rule

    /**
     * Is this month a whole month of real data?
     *
     * @param array<string, mixed>                       $shopMonths 'YYYY-MM' => (anything) for months with at least one real sale
     * @param array{end: string|null, start: string|null} $real      RealSales::settings() (empty: no gap)
     */
    public static function isCompleteMonth(int $year, int $month, array $shopMonths, ?string $firstSale, ?string $lastSale, array $real = []): bool
    {
        if ($firstSale === null || $lastSale === null) {
            return false;
        }
        $ym = sprintf('%04d-%02d', $year, $month);
        if (! isset($shopMonths[$ym])) {
            return false;
        }
        if ($real !== [] && RealSales::monthExcluded($ym, $real + ['end' => null, 'start' => null])) {
            return false; // the gap between the official history and real use, or a partial end / start month
        }

        $firstYm = substr($firstSale, 0, 7);
        $lastYm  = substr($lastSale, 0, 7);
        if ($ym < $firstYm || $ym > $lastYm) {
            return false; // before the data starts / after the last recorded sale
        }
        if ($ym === $firstYm && (int) substr($firstSale, 8, 2) > 1) {
            return false; // the first month is partial unless the first sale was on the 1st
        }
        if ($ym === $lastYm && (int) substr($lastSale, 8, 2) < RealSales::daysIn($ym)) {
            return false; // the last month is partial unless the last sale was on its last day
        }

        return true;
    }

    /**
     * The current month and the 12 months after it, as [year, month] pairs.
     *
     * @return array{current: array{0: int, 1: int}, next: list<array{0: int, 1: int}>}
     */
    public static function targets(string $today): array
    {
        $y    = (int) substr($today, 0, 4);
        $m    = (int) substr($today, 5, 2);
        $next = [];
        for ($i = 1; $i <= 12; $i++) {
            $t      = $y * 12 + ($m - 1) + $i;
            $next[] = [intdiv($t, 12), $t % 12 + 1];
        }

        return ['current' => [$y, $m], 'next' => $next];
    }

    /**
     * One target month: the average of that month over the last 3 complete years before $year.
     *
     * @param array<int, array<int, int|float>> $units    year => month => units
     * @param callable(int, int): bool          $complete is (year, month) a whole month of real data?
     *
     * @return array{year: int, month: int, ym: string, name: string, short: string, projection: float|null, min: int|null, max: int|null, years: list<int>, last_year: int|null}
     */
    public static function month(array $units, int $year, int $month, callable $complete): array
    {
        $values = [];
        for ($y = $year - 1; $y >= $year - 30 && count($values) < self::YEARS_USED; $y--) {
            if ($complete($y, $month)) {
                $values[$y] = (int) round((float) ($units[$y][$month] ?? 0));
            }
        }

        return [
            'year'       => $year,
            'month'      => $month,
            'ym'         => sprintf('%04d-%02d', $year, $month),
            'name'       => self::monthName($month) . ' ' . $year,
            'short'      => self::MONTH_SHORT[$month - 1] . ' ' . $year,
            'projection' => $values === [] ? null : round(array_sum($values) / count($values), 2),
            'min'        => $values === [] ? null : min($values),
            'max'        => $values === [] ? null : max($values),
            'years'      => array_keys($values), // newest first
            // The real sales of the same month one year earlier, only when that month is complete.
            'last_year'  => $complete($year - 1, $month) ? (int) round((float) ($units[$year - 1][$month] ?? 0)) : null,
        ];
    }

    /**
     * The projection for the current month and the next 12.
     *
     * @return array{current: array, months: list<array>}
     */
    public static function project(array $units, array $shopMonths, ?string $firstSale, ?string $lastSale, string $today, array $real = []): array
    {
        $complete = static fn (int $y, int $m): bool => self::isCompleteMonth($y, $m, $shopMonths, $firstSale, $lastSale, $real);
        $targets  = self::targets($today);

        return [
            'current' => self::month($units, $targets['current'][0], $targets['current'][1], $complete),
            'months'  => array_map(static fn (array $t) => self::month($units, $t[0], $t[1], $complete), $targets['next']),
        ];
    }

    // ------------------------------------------------------------------ everything the page and the PDF show

    /**
     * @param array{type: string, id: string|null, label: string} $scope
     *
     * @return array<string, mixed>
     */
    public static function assemble(array $units, array $shopMonths, ?string $firstSale, ?string $lastSale, string $today, array $real = [], array $scope = ['type' => 'all', 'id' => null, 'label' => 'All items']): array
    {
        $p      = self::project($units, $shopMonths, $firstSale, $lastSale, $today, $real);
        $months = $p['months'];
        $range  = $months[0]['short'] . ' – ' . $months[11]['short'];

        $busiest = null;
        foreach ($months as $m) {
            // A month that rounds to 0 (under 0.5) is not a "busiest month".
            if ($m['projection'] !== null && $m['projection'] >= 0.5 && ($busiest === null || $m['projection'] > $busiest['projection'])) {
                $busiest = $m; // ties go to the earlier month
            }
        }

        return [
            'today'        => $today,
            'scope'        => $scope,
            'labels'       => array_column($months, 'short'),
            'months'       => $months,
            'current'      => $p['current'],
            'projection'   => array_column($months, 'projection'),
            'min'          => array_column($months, 'min'),
            'max'          => array_column($months, 'max'),
            'lastYear'     => array_column($months, 'last_year'),
            'busiest'      => $busiest,
            // Every projected month rounds to 0: "very few sales" instead of a busiest month (item view).
            'veryFew'      => $busiest === null && count(array_filter($months, static fn ($m) => $m['projection'] !== null)) > 0,
            'hasData'      => count(array_filter($months, static fn ($m) => $m['projection'] !== null)) > 0,
            'rangeLabel'   => $range,
            'title'        => 'Projected items sold per month · ' . $scope['label'] . ' · ' . $range . ' (next 12 months)',
            'method'       => self::METHOD,
            'seriesName'   => self::SERIES_NAME,
            'lastYearName' => self::LAST_YEAR_NAME,
        ];
    }

    // ------------------------------------------------------------------ the database

    /**
     * The shop's real-sales facts: months with a real sale, the first and the effective last sale. With a history end
     * set and real use not started, the history end is the last day of data (the owner says the history is complete
     * up to it).
     *
     * @return array{months: array<string, true>, first: string|null, last: string|null, real: array{end: string|null, start: string|null}}
     */
    public static function shop(?array $real = null): array
    {
        $real ??= RealSales::settings();
        $db     = db_connect();

        $months  = [];
        $builder = RealSales::apply($db->table('sales_transaction')->select('SUBSTR(sale_date, 1, 7) AS ym', false), null, $real);
        foreach ($builder->groupBy('SUBSTR(sale_date, 1, 7)', false)->get()->getResultArray() as $row) {
            $months[(string) $row['ym']] = true;
        }
        $range = RealSales::apply($db->table('sales_transaction')->select('MIN(sale_date) AS first_sale, MAX(sale_date) AS last_sale', false), null, $real)
            ->get()->getRowArray();

        $first = $range['first_sale'] ?? null;
        $last  = $range['last_sale'] ?? null;
        if ($last !== null && $real['end'] !== null && $real['start'] === null) {
            $last = $real['end'];
        }

        return ['months' => $months, 'first' => $first, 'last' => $last, 'real' => $real];
    }

    /**
     * Real units sold per month for a scope: year => month => units. One grouped query.
     *
     * @param array{type: string, id: string|null} $scope type all | item | supplier | none
     *
     * @return array<int, array<int, int>>
     */
    public static function units(array $scope, ?array $real = null): array
    {
        $builder = db_connect()->table('sales_item si')
            ->select('SUBSTR(st.sale_date, 1, 7) AS ym, SUM(si.quantity_sold) AS total', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id');
        RealSales::apply($builder, 'st', $real);
        self::scopeFilter($builder, $scope);

        $units = [];
        foreach ($builder->groupBy('SUBSTR(st.sale_date, 1, 7)', false)->get()->getResultArray() as $row) {
            $units[(int) substr((string) $row['ym'], 0, 4)][(int) substr((string) $row['ym'], 5, 2)] = (int) $row['total'];
        }

        return $units;
    }

    /**
     * Real units sold per item per month: item_id => year => month => units. One grouped query (for the order
     * suggestions, which need every item of the scope).
     *
     * @return array<string, array<int, array<int, int>>>
     */
    public static function unitsByItem(array $scope, ?array $real = null): array
    {
        $builder = db_connect()->table('sales_item si')
            ->select('si.item_id, SUBSTR(st.sale_date, 1, 7) AS ym, SUM(si.quantity_sold) AS total', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id');
        RealSales::apply($builder, 'st', $real);
        self::scopeFilter($builder, $scope);

        $out = [];
        foreach ($builder->groupBy('si.item_id, SUBSTR(st.sale_date, 1, 7)', false)->get()->getResultArray() as $row) {
            $out[(string) $row['item_id']][(int) substr((string) $row['ym'], 0, 4)][(int) substr((string) $row['ym'], 5, 2)] = (int) $row['total'];
        }

        return $out;
    }

    /** The scope's filter on a sales_item si query. */
    public static function scopeFilter(\CodeIgniter\Database\BaseBuilder $builder, array $scope): void
    {
        switch ($scope['type'] ?? 'all') {
            case 'item':
                $builder->where('si.item_id', (string) $scope['id']);
                break;

            case 'supplier':
                $builder->join('products p', 'p.item_id = si.item_id')->where('p.supplier_id', (string) $scope['id']);
                break;

            case 'none': // no main supplier, or one that no longer exists (SupplierTrend's rule)
                $builder->join('products p', 'p.item_id = si.item_id', 'left')
                    ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left')
                    ->where('s.supplier_id IS NULL', null, false);
                break;
        }
    }

    /**
     * Reads the real monthly totals and builds the projection for a scope.
     *
     * @param array{type: string, id: string|null, label: string} $scope
     *
     * @return array<string, mixed>
     */
    public static function build(array $scope = ['type' => 'all', 'id' => null, 'label' => 'All items'], ?string $today = null): array
    {
        $shop = self::shop();

        return self::assemble(self::units($scope, $shop['real']), $shop['months'], $shop['first'], $shop['last'], $today ?? RealSales::today(), $shop['real'], $scope);
    }

    /**
     * Suppliers that are the main supplier of at least one active size (id => label, by name), plus "No main
     * supplier" when an active size has none (or one that no longer exists).
     *
     * @return array<string, string>
     */
    public static function supplierOptions(): array
    {
        $rows = db_connect()->table('products p')
            ->select('p.supplier_id, s.supplier_id AS found, s.company_name, s.is_sample, s.is_active')
            ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left')
            ->where('p.is_active', 1)
            ->groupBy('p.supplier_id, s.supplier_id, s.company_name, s.is_sample, s.is_active')
            ->get()->getResultArray();

        $options = [];
        $none    = false;
        foreach ($rows as $r) {
            if ($r['found'] === null) {
                $none = true;

                continue;
            }
            $options[(string) $r['found']] = SupplierTrend::supplierLabel([
                'name' => (string) ($r['company_name'] ?? $r['found']), 'sample' => (int) $r['is_sample'] === 1, 'archived' => (int) $r['is_active'] === 0,
            ]);
        }
        natcasesort($options);
        if ($none) {
            $options[self::NONE] = SupplierTrend::NONE_NAME;
        }

        return $options;
    }
}
