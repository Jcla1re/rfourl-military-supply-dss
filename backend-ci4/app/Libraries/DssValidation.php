<?php

namespace App\Libraries;

use App\Models\SecurityLogModel;

/**
 * Validation of the DSS outputs (Procurement Report > Validation). It MEASURES the DSS and never changes it: SS, ROP,
 * EOQ, Order Qty, the K-Means classes and every saved result are computed by DssFormulas and the K-Means service
 * exactly as `dss:run` does, and nothing is written to the database (SELECT queries only; the result is cached in
 * writable/dss-validation.json).
 *
 * Part 1, policy backtest. For each holdout year (the last three complete official years) the DSS inputs are
 * rebuilt as of Dec 31 of the year before, from sales up to then only (the same 730-day window, DssFormulas, the
 * K-Means classes of that date). The SYSTEM policy (order Order Qty when stock + on order <= ROP) and the OWNER's
 * rule (order the usual quantity when stock + on order <= a "low" threshold) are then replayed day by day over the
 * holdout year with the real daily sales (PolicySimulation::replay). Both are built twice: with all sales and without
 * the lines flagged as bulk. Neither scenario is primary.
 * Monte Carlo: 1,000 simulated years per item from the same base window, system policy only.
 *
 * Part 2, K-Means cluster validity: ml-service POST /validity, on the features of the latest saved DSS run.
 *
 * Every assumption is stored with the result (assumptions()) and shown on the page and in the export.
 */
class DssValidation
{
    public const SEED = 2026;

    public const RUNS = 1000;

    public const WARMUP = 90;

    public const HOLDOUTS = 3;

    /** An item needs this many units a year, on average, in the 730-day window before the holdout year. */
    public const MIN_YEARLY_UNITS = 24;

    public const START_STOCK = 20;

    public const OWNER_LOW = 2;

    public const OWNER_LOW_SENSITIVITY = [0, 5];

    public const DELAY_SHARE = 20;

    public const DELAY_MIN = 14;

    public const DELAY_MAX = 28;

    public const DELAY_REPEATS = 200;

    public const TARGETS = ['A' => 0.95, 'B' => 0.90, 'C' => 0.85];

    public const SCENARIOS = ['all' => 'All sales', 'nobulk' => 'Without bulk-flagged lines'];

    public const NO_HISTORY_END = "Set 'Official history ends' in Settings to see the validation.";

    public const LIVE_NOTE = 'Live DSS results currently include sales after the official history end until the next fix.';

    /** variant => label */
    public const VARIANTS = [
        'system'   => 'System (ROP / Order Qty)',
        'owner2'   => "Owner's rule (low = 2)",
        'owner0'   => "Owner's rule (low = 0)",
        'owner5'   => "Owner's rule (low = 5)",
        'system_s' => 'System, starts at ROP + Order Qty',
        'owner2_s' => "Owner's rule (low = 2), starts at the system's ROP + Order Qty",
        'system_d' => 'System, with delayed deliveries',
        'owner2_d' => "Owner's rule (low = 2), with delayed deliveries",
    ];

    public const CSV_SUMMARY_HEADER = ['scenario', 'holdout', 'class', 'policy', 'items', 'stockout days', 'demand (pcs)', 'lost (pcs)', 'lost (pesos)', 'fill rate (%)', 'cycle service level (%)', 'class target (%)', 'orders', 'average stock (pcs, sum of items)', 'ordering cost', 'holding cost', 'total cost (no shortage cost)', 'shortage cost', 'total cost (with shortage cost)'];

    public const CSV_TEST_HEADER = ['scenario', 'holdout', 'owner low', 'measure', 'pairs used', 'system lower', 'system higher', 'equal (dropped)', 'Wilcoxon p-value (two-sided, exact)'];

    public const CSV_MC_HEADER = ['scenario', 'holdout', 'class', 'items', 'runs per item', 'achieved cycle service level (%)', 'class target (%)', 'achieved fill rate (%)'];

    public const CSV_ITEM_HEADER = ['scenario', 'holdout', 'item id', 'item', 'size', 'class (as of the day before the holdout)', 'lead time (days)', 'safety stock', 'ROP', 'EOQ', 'Order Qty', 'avg units per year in the 730-day window', 'policy', 'stockout days', 'demand (pcs)', 'lost (pcs)', 'lost (pesos)', 'orders', 'average stock', 'ordering cost', 'holding cost', 'total cost (no shortage cost)', 'total cost (with shortage cost)', 'cycles', 'cycles with a stockout', 'Monte Carlo cycle service level (%)', 'Monte Carlo fill rate (%)'];

    // ------------------------------------------------------------------ history

    /**
     * The last three calendar years that are completely inside the official history.
     *
     * @return list<int> oldest first; empty without a history end
     */
    public static function holdoutYears(?string $historyEnd): array
    {
        if ($historyEnd === null) {
            return [];
        }
        $last = (int) substr($historyEnd, 0, 4) - (substr($historyEnd, 5) === '12-31' ? 0 : 1);

        return range($last - self::HOLDOUTS + 1, $last);
    }

    // ------------------------------------------------------------------ compute

    /**
     * Runs the whole validation (minutes at the default 1,000 Monte Carlo runs).
     *
     * @param callable(list<array>): ?array      $cluster  items [{item_id, avg_daily_demand, demand_std_dev, ...}] => item_id => ['class', 'z'] or null
     * @param callable(list<array>): ?array|null $validity items => the K-Means validity scores, or null (skipped)
     * @param array{runs?: int, delayRepeats?: int, progress?: callable, now?: string} $o
     *
     * @return array the cached result
     */
    public static function compute(callable $cluster, ?callable $validity = null, array $o = []): array
    {
        $runs     = $o['runs'] ?? self::RUNS;
        $repeats  = $o['delayRepeats'] ?? self::DELAY_REPEATS;
        $progress = $o['progress'] ?? static function (string $m): void {};
        $db       = db_connect();
        $real     = RealSales::settings();
        $years    = self::holdoutYears($real['end']);
        $now      = $o['now'] ?? self::now();

        if ($years === []) {
            return ['status' => 'no_history_end', 'message' => self::NO_HISTORY_END, 'generated_at' => $now];
        }

        $params = $db->table('dss_parameters')->get()->getRowArray();
        if (! $params) {
            throw new \RuntimeException('dss_parameters is empty.');
        }
        $S        = (float) $params['ordering_cost'];
        $H        = (float) $params['holding_cost_per_unit'];
        $lookback = (int) $params['demand_lookback_days'];
        $minQty   = (int) ($params['minimum_order_qty'] ?? 5);
        $ownerQty = (int) ($params['owner_usual_order_qty'] ?? 20);
        $defaultZ = (float) $params['z_score'];
        if ($H <= 0) {
            throw new \RuntimeException('Holding cost per unit must be greater than zero.');
        }

        $products = $db->table('products p')
            ->select('p.item_id, p.item_name, p.size, p.unit_cost, p.selling_price, p.supplier_min_qty, s.lead_time_days')
            ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left')
            ->where('p.is_active', 1)->orderBy('p.item_id')->get()->getResultArray();

        $firstAsOf = ($years[0] - 1) . '-12-31';
        $from      = DssFormulas::windowStart(new \DateTimeImmutable($firstAsOf), $lookback)->format('Y-m-d');
        $to        = end($years) . '-12-31';
        $daily     = self::dailySales($from, $to, $real);

        $result = [
            'status'       => 'ok',
            'generated_at' => $now,
            'signature'    => self::signature(),
            'history_end'  => $real['end'],
            'years'        => $years,
            'assumptions'  => self::assumptions($years, $S, $H, $lookback, $minQty, $ownerQty, $runs, $repeats, $products),
            'scenarios'    => [],
            'kmeans'       => null,
        ];

        foreach (array_keys(self::SCENARIOS) as $scenario) {
            foreach ($years as $year) {
                $progress("{$scenario} {$year}: DSS inputs and replay");
                $result['scenarios'][$scenario][(string) $year] = self::holdout(
                    $scenario, $year, $products, $daily[$scenario], $cluster,
                    compact('S', 'H', 'lookback', 'minQty', 'ownerQty', 'defaultZ', 'runs', 'repeats'), $progress
                );
            }
        }

        if ($validity !== null) {
            $progress('K-Means validity');
            $result['kmeans'] = $validity(self::kmeansItems($db));
        }

        return $result;
    }

    /**
     * Daily units per item for both scenarios: 'all' counts every real sale line, 'nobulk' leaves out lines flagged
     * as bulk. Real sales only (not voided, not after the official history end).
     *
     * @return array{all: array<string, array<string, int>>, nobulk: array<string, array<string, int>>}
     */
    private static function dailySales(string $from, string $to, array $real): array
    {
        $builder = db_connect()->table('sales_item si')
            ->select('si.item_id, SUBSTR(st.sale_date, 1, 10) AS d, SUM(si.quantity_sold) AS total, SUM(CASE WHEN si.is_bulk = 1 THEN si.quantity_sold ELSE 0 END) AS bulk', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->where('st.sale_date >=', $from . ' 00:00:00')
            ->where('st.sale_date <', (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
        RealSales::apply($builder, 'st', $real);

        $out = ['all' => [], 'nobulk' => []];
        foreach ($builder->groupBy('si.item_id, SUBSTR(st.sale_date, 1, 10)', false)->get()->getResultArray() as $r) {
            $out['all'][$r['item_id']][$r['d']] = (int) $r['total'];
            $nobulk = (int) $r['total'] - (int) $r['bulk'];
            if ($nobulk > 0) {
                $out['nobulk'][$r['item_id']][$r['d']] = $nobulk;
            }
        }

        return $out;
    }

    /**
     * One scenario, one holdout year: the DSS inputs as of Dec 31 before it, and every policy replayed.
     *
     * @return array{asOf: string, window: array{0: string, 1: string}, classCounts: array, active: int, qualifying: int, noClass: int, items: list<array>}
     */
    private static function holdout(string $scenario, int $year, array $products, array $daily, callable $cluster, array $p, callable $progress): array
    {
        $asOf   = ($year - 1) . '-12-31';
        $start  = DssFormulas::windowStart(new \DateTimeImmutable($asOf), $p['lookback']);
        $dates  = self::dates($start->format('Y-m-d'), $asOf);
        $yDates = self::dates($year . '-01-01', $year . '-12-31');

        // Pass 1 (as dss:run): demand statistics of every active item, from sales up to the as-of date only.
        $stats    = [];
        $features = [];
        foreach ($products as $row) {
            $id      = $row['item_id'];
            $series  = [];
            foreach ($dates as $d) {
                $series[] = $daily[$id][$d] ?? 0;
            }
            $st            = DssFormulas::demandStats($series);
            $lead          = $row['lead_time_days'] !== null ? (int) $row['lead_time_days'] : 7;
            $stats[$id]    = ['series' => $series, 'avg' => $st['avg'], 'std' => $st['std'], 'lead' => $lead];
            $features[]    = ['item_id' => $id, 'unit_cost' => (float) ($row['unit_cost'] ?? 0), 'avg_daily_demand' => $st['avg'], 'demand_std_dev' => $st['std'], 'lead_time_days' => $lead];
        }

        $classes = $cluster($features);
        if ($classes === null) {
            throw new \RuntimeException('The K-Means service could not classify the items as of ' . $asOf . '. Start it and run the validation again.');
        }

        $counts  = ['A' => 0, 'B' => 0, 'C' => 0];
        $items   = [];
        $noClass = 0;
        $active  = count($products);
        foreach ($products as $row) {
            $id = $row['item_id'];
            $st = $stats[$id];
            $cl = $classes[$id] ?? null;
            if ($cl !== null && isset($counts[$cl['class']])) {
                $counts[$cl['class']]++;
            }
            if (array_sum($st['series']) * 365 / count($st['series']) < self::MIN_YEARLY_UNITS) {
                continue;
            }
            if ($cl === null || ! isset($counts[$cl['class']])) {
                $noClass++;
                continue;
            }

            // Pass 2 (as dss:run): the item's own Z, then SS, ROP, EOQ and Order Qty with DssFormulas.
            $z      = $cl['z'] ?? $p['defaultZ'];
            $annual = DssFormulas::annualDemand($st['avg']);
            $ss     = DssFormulas::safetyStock((float) $z, $st['std'], $st['lead']);
            $rop    = DssFormulas::reorderPoint($st['avg'], $st['lead'], $ss);
            $eoq    = DssFormulas::eoq($annual, $p['S'], $p['H']);
            $qty    = DssFormulas::orderQty($eoq, $p['minQty'], $row['supplier_min_qty'] !== null ? (int) $row['supplier_min_qty'] : null);

            $cost   = $row['unit_cost'] !== null ? (float) $row['unit_cost'] : null;
            $price  = $row['selling_price'] !== null ? (float) $row['selling_price'] : null;
            $margin = $cost !== null && $price !== null ? max(0.0, $price - $cost) : 0.0;

            $warm   = array_slice($st['series'], -self::WARMUP);
            $demand = $warm;
            foreach ($yDates as $d) {
                $demand[] = $daily[$id][$d] ?? 0;
            }

            $item = [
                'id' => $id, 'name' => (string) $row['item_name'], 'size' => (string) ($row['size'] ?? ''),
                'class' => $cl['class'], 'lead' => $st['lead'], 'ss' => $ss, 'rop' => $rop, 'eoq' => $eoq, 'qty' => $qty,
                'yearly' => round(array_sum($st['series']) * 365 / count($st['series']), 2),
                'margin' => $margin, 'noMargin' => $cost === null || $price === null,
                'v' => self::policies($demand, $rop, $qty, $st['lead'], $p, $margin, crc32(self::SEED . "|delay|{$scenario}|{$id}|{$year}")),
            ];
            $item['mc'] = PolicySimulation::monteCarlo($st['series'], $rop, $qty, $st['lead'], crc32(self::SEED . "|mc|{$id}|{$year}"), $p['runs']);
            $items[] = $item;
        }
        $progress("  {$scenario} {$year}: " . count($items) . ' items replayed');

        return [
            'asOf' => $asOf, 'window' => [$start->format('Y-m-d'), $asOf], 'active' => $active,
            'classCounts' => $counts, 'qualifying' => count($items), 'noClass' => $noClass, 'items' => $items,
        ];
    }

    /**
     * Every policy variant of one item over the same demand. Metrics are the replay result plus its costs.
     *
     * @param list<int> $demand warm-up days first
     */
    private static function policies(array $demand, int $rop, int $qty, int $lead, array $p, float $margin, int $delaySeed): array
    {
        $own   = $p['ownerQty'];
        $warm  = self::WARMUP;
        $m     = static fn (array $r): array => self::metrics($r, PolicySimulation::costs($r, $p['S'], $p['H'], $margin), $margin);
        $owner = static fn (int $low, int $start, int|array $l) => $m(PolicySimulation::replay($demand, $warm, $low, $own, $l, $start));
        $sys   = static fn (int $start, int|array $l) => $m(PolicySimulation::replay($demand, $warm, $rop, $qty, $l, $start));

        $v = [
            'system' => $sys(self::START_STOCK, $lead),
            'owner2' => $owner(self::OWNER_LOW, self::START_STOCK, $lead),
        ];
        foreach (self::OWNER_LOW_SENSITIVITY as $low) {
            $v['owner' . $low] = $owner($low, self::START_STOCK, $lead);
        }
        $v['system_s'] = $sys($rop + $qty, $lead);
        $v['owner2_s'] = $owner(self::OWNER_LOW, $rop + $qty, $lead);

        // Delays: the same random delays for both policies, averaged over the repeats.
        $sumS = [];
        $sumO = [];
        for ($rep = 0; $rep < $p['repeats']; $rep++) {
            $leads = PolicySimulation::delayedLeads(count($demand), $lead, $delaySeed + $rep, self::DELAY_SHARE / 100, self::DELAY_MIN, self::DELAY_MAX);
            foreach ($sys(self::START_STOCK, $leads) as $k => $val) {
                $sumS[$k] = ($sumS[$k] ?? 0) + $val;
            }
            foreach ($owner(self::OWNER_LOW, self::START_STOCK, $leads) as $k => $val) {
                $sumO[$k] = ($sumO[$k] ?? 0) + $val;
            }
        }
        $avg = static fn (array $sum): array => array_map(static fn ($x) => round($x / max(1, $p['repeats']), 6), $sum);
        $v['system_d'] = $avg($sumS);
        $v['owner2_d'] = $avg($sumO);

        return $v;
    }

    private static function metrics(array $r, array $c, float $margin): array
    {
        return [
            'days' => $r['days'], 'demand' => $r['demand'], 'lost' => $r['lost'], 'stockoutDays' => $r['stockoutDays'],
            'orders' => $r['orders'], 'avgStock' => round($r['avgStock'], 6), 'cycles' => $r['cycles'], 'shortCycles' => $r['shortCycles'],
            'ordering' => round($c['ordering'], 6), 'holding' => round($c['holding'], 6), 'shortage' => round($c['shortage'], 6),
            'total' => round($c['total'], 6), 'totalWithShortage' => round($c['totalWithShortage'], 6),
        ];
    }

    /** @return list<string> */
    private static function dates(string $from, string $to): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    // ------------------------------------------------------------------ assumptions

    /** Every assumption, shown on the page and in the export. @return list<string> */
    public static function assumptions(array $years, float $S, float $H, int $lookback, int $minQty, int $ownerQty, int $runs, int $repeats, array $products): array
    {
        $noCost = count(array_filter($products, static fn ($r) => $r['unit_cost'] === null || $r['selling_price'] === null));
        $first  = $years[0];
        $last   = end($years);

        return [
            "Holdout years: {$first}–{$last} (the last three complete years inside 'Official history ends'). For each, the DSS inputs are rebuilt as of Dec 31 of the year before, using only sales up to that day: the same {$lookback}-day window, the same DssFormulas, and the K-Means classes of that date (no class look-ahead).",
            "Only official sales are used (not voided, none after 'Official history ends'). The first holdout's window begins before the first recorded sale, so its earliest days count as zero demand.",
            'Items included: active items that averaged at least ' . self::MIN_YEARLY_UNITS . ' units a year in the ' . $lookback . '-day window before the holdout year.',
            'Bulk sales: both scenarios are shown. "All sales" uses every real sale line; "Without bulk-flagged lines" leaves the bulk-flagged lines out of everything (DSS inputs, classes, the item threshold and the replayed demand). Neither is marked primary.',
            "Ordering cost S = ₱" . number_format($S, 2) . ' per order and holding cost H = ₱' . number_format($H, 2) . ' per unit per year, the current values in Settings. Supplier lead times, supplier minimum quantities, selling prices and unit costs are also the current ones, not the ones of the holdout year.',
            "System policy: when stock on hand + on order <= ROP, order the item's Order Qty (EOQ, never below the system minimum of {$minQty} or the supplier's minimum). One review per day, one order at a time; it arrives after the supplier's current lead time (at least one day).",
            "Owner's rule: when stock on hand + on order <= \"low\", order the owner's usual quantity of {$ownerQty}. \"Low\" = " . self::OWNER_LOW . ' in the main comparison, with ' . implode(' and ', self::OWNER_LOW_SENSITIVITY) . ' as sensitivity checks. This is an assumption about how the owner orders, not a recorded rule.',
            'Both policies start each holdout year (after a ' . self::WARMUP . '-day warm-up on the 90 days before it) with ' . self::START_STOCK . ' pieces. Sensitivity check: both start at the system\'s own level, ROP + Order Qty.',
            'Demand that cannot be served from stock is a lost sale (no back-orders). Fill rate = pieces served / pieces demanded. A stockout day is a day with unmet demand.',
            'Cycle service level = the share of order cycles (delivery to delivery inside the year; the first and last, partial cycles count) with no unmet demand. It is compared with the class target (A 95%, B 90%, C 85%).',
            'Ordering cost = S × orders placed in the year. Holding cost = H × the average end-of-day stock × (days / 365). Shortage cost = lost pieces × (selling price − unit cost), 0 when the margin is not positive' . ($noCost > 0 ? " ({$noCost} active items have no unit cost or selling price and count a margin of 0)" : '') . '. Total cost is shown with and without the shortage cost; lost pieces and lost pesos are separate columns.',
            'Delays (sensitivity check only): ' . self::DELAY_SHARE . '% of orders take ' . self::DELAY_MIN . '–' . self::DELAY_MAX . ' days to arrive instead of the supplier\'s lead time; the same random delays hit both policies; results are the average of ' . $repeats . ' repeats.',
            "Monte Carlo: {$runs} simulated years per item (fixed seed). Each simulated day is a random day of the item's {$lookback}-day window before the holdout (zero days included), the system policy is replayed after the " . self::WARMUP . '-day warm-up, starting at ROP + Order Qty. Per class: the mean over items.',
            'Wilcoxon signed-rank test (two-sided, exact), paired per item, system minus owner, on total cost and stockout days; items with equal results are dropped. "Combined" adds each item\'s years together first. With few items the test has little power.',
            'The seeds are fixed, so the same data gives the same result. Nothing in the DSS was tuned to improve these numbers.',
            self::LIVE_NOTE,
        ];
    }

    // ------------------------------------------------------------------ summaries (from the cached rows)

    /**
     * Totals over a list of item-year records for one variant.
     *
     * @param list<array> $records items with 'v'
     *
     * @return array<string, float|int|null>
     */
    public static function aggregate(array $records, string $variant): array
    {
        $t = ['items' => 0, 'stockoutDays' => 0, 'demand' => 0, 'lost' => 0, 'lostPesos' => 0.0, 'orders' => 0, 'avgStock' => 0.0, 'cycles' => 0, 'shortCycles' => 0, 'ordering' => 0.0, 'holding' => 0.0, 'total' => 0.0, 'shortage' => 0.0, 'totalWithShortage' => 0.0];
        foreach ($records as $r) {
            $m = $r['v'][$variant];
            $t['items']++;
            foreach (['stockoutDays', 'demand', 'lost', 'orders', 'avgStock', 'cycles', 'shortCycles', 'ordering', 'holding', 'total', 'shortage', 'totalWithShortage'] as $k) {
                $t[$k] += $m[$k];
            }
        }
        $t['lostPesos'] = $t['shortage'];
        $t['fill']      = $t['demand'] > 0 ? 1 - $t['lost'] / $t['demand'] : null;
        $t['csl']       = $t['cycles'] > 0 ? 1 - $t['shortCycles'] / $t['cycles'] : null;

        return $t;
    }

    /**
     * The tables of one scenario: per holdout (and "Combined") and per class (and "All"): every variant aggregated,
     * the Wilcoxon tests and the Monte Carlo means.
     *
     * @return array{groups: array<string, array>, tests: list<array>, mc: array<string, array>}
     */
    public static function summary(array $scenario): array
    {
        $groups = [];
        foreach ($scenario as $year => $h) {
            $groups[(string) $year] = $h['items'];
        }
        $combined = [];
        foreach ($groups as $items) {
            array_push($combined, ...$items);
        }
        $groups['Combined'] = $combined;

        $out = ['groups' => [], 'tests' => [], 'mc' => []];
        foreach ($groups as $label => $items) {
            foreach (['A', 'B', 'C', 'All'] as $class) {
                $sel = $class === 'All' ? $items : array_values(array_filter($items, static fn ($i) => $i['class'] === $class));
                $row = ['items' => count($sel), 'variants' => []];
                if ($sel !== []) {
                    foreach (array_keys(self::VARIANTS) as $variant) {
                        $row['variants'][$variant] = self::aggregate($sel, $variant);
                    }
                    $mcCsl  = array_column(array_column($sel, 'mc'), 'csl');
                    $fills  = array_filter(array_column(array_column($sel, 'mc'), 'fill'), static fn ($x) => $x !== null);
                    $row['mc'] = ['csl' => array_sum($mcCsl) / count($mcCsl), 'fill' => $fills === [] ? null : array_sum($fills) / count($fills)];
                }
                $out['groups'][$label][$class] = $row;
            }

            // Wilcoxon: per item (Combined: each item's years added together).
            $paired = $label === 'Combined' ? self::perItem($items) : $items;
            foreach (['owner2' => self::OWNER_LOW, 'owner0' => 0, 'owner5' => 5] as $owner => $low) {
                foreach (['total' => 'Total cost (no shortage cost)', 'totalWithShortage' => 'Total cost (with shortage cost)', 'stockoutDays' => 'Stockout days'] as $key => $name) {
                    $test = PolicySimulation::wilcoxon(
                        array_map(static fn ($i) => $i['v']['system'][$key], $paired),
                        array_map(static fn ($i) => $i['v'][$owner][$key], $paired)
                    );
                    $out['tests'][] = ['holdout' => $label, 'low' => $low, 'measure' => $name] + $test;
                }
            }
        }

        return $out;
    }

    /** Adds every item's years together (the Wilcoxon "Combined" pairs one number per item). */
    private static function perItem(array $records): array
    {
        $by = [];
        foreach ($records as $r) {
            $id = $r['id'];
            if (! isset($by[$id])) {
                $by[$id] = $r;
                continue;
            }
            foreach ($r['v'] as $variant => $m) {
                foreach (['stockoutDays', 'total', 'totalWithShortage'] as $k) {
                    $by[$id]['v'][$variant][$k] += $m[$k];
                }
            }
        }

        return array_values($by);
    }

    // ------------------------------------------------------------------ the K-Means service

    /** Default $cluster: POST /cluster, as dss:run does. @return array<string, array{class: string, z: float|null}>|null */
    public static function mlCluster(array $items): ?array
    {
        $body = self::post('/cluster', ['items' => $items, 'n_clusters' => 3]);
        if ($body === null || ! isset($body['clusters'])) {
            return null;
        }
        $out = [];
        foreach ($body['clusters'] as $c) {
            if (! empty($c['abc_class'])) {
                $out[$c['item_id']] = ['class' => $c['abc_class'], 'z' => isset($c['z_score']) ? (float) $c['z_score'] : null];
            }
        }

        return $out;
    }

    /** Default $validity: POST /validity (read-only scores). @return array|null */
    public static function mlValidity(array $items): ?array
    {
        $body = self::post('/validity', ['items' => $items, 'n_clusters' => 3], 600);

        return is_array($body) && isset($body['scores']) ? $body : null;
    }

    private static function post(string $path, array $payload, int $timeout = 60): ?array
    {
        $url = rtrim((string) env('ML_SERVICE_URL', 'http://127.0.0.1:5001'), '/') . $path;
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $body = is_string($response) ? json_decode($response, true) : null;

        return $status === 200 && is_array($body) ? $body : null;
    }

    /** The features of the latest saved DSS run (what the saved classes were made from). @return list<array> */
    public static function kmeansItems($db = null): array
    {
        $db ??= db_connect();
        $latest = $db->table('pdss_computation pc')
            ->select('pc.item_id, pc.avg_daily_demand, pc.demand_std_dev, pc.lead_time_days, p.unit_cost')
            ->join('products p', 'p.item_id = pc.item_id')
            ->where('p.is_active', 1)
            ->where('pc.computation_id IN (SELECT MAX(computation_id) FROM pdss_computation GROUP BY item_id)', null, false)
            ->orderBy('pc.item_id')->get()->getResultArray();

        return array_map(static fn ($r) => [
            'item_id' => $r['item_id'], 'unit_cost' => (float) ($r['unit_cost'] ?? 0),
            'avg_daily_demand' => (float) $r['avg_daily_demand'], 'demand_std_dev' => (float) $r['demand_std_dev'],
            'lead_time_days' => (int) $r['lead_time_days'],
        ], $latest);
    }

    // ------------------------------------------------------------------ cache, lock, stale

    private static ?string $dir = null;

    /** Where the cached result, the lock and the last-run note live (writable/ unless a test points elsewhere). */
    public static function useDirectory(?string $dir): void
    {
        self::$dir = $dir === null ? null : rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
    }

    private static function dir(): string
    {
        return self::$dir ?? WRITEPATH;
    }

    public static function cacheFile(): string
    {
        return self::dir() . 'dss-validation.json';
    }

    public static function lockFile(): string
    {
        return self::dir() . 'dss-validation.lock';
    }

    public static function lastFile(): string
    {
        return self::dir() . 'dss-validation-last.json';
    }

    public const LOCK_TTL = 3600;

    /** The shop's time (app timezone, Asia/Manila) as 'Y-m-d H:i:s': the run date shown on the page. */
    public static function now(): string
    {
        return \CodeIgniter\I18n\Time::now(config('App')->appTimezone)->format('Y-m-d H:i:s');
    }

    public static function load(): ?array
    {
        $file = self::cacheFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) && ($data['status'] ?? '') === 'ok' ? $data : null;
    }

    public static function save(array $result): void
    {
        $tmp = self::cacheFile() . '.tmp';
        file_put_contents($tmp, json_encode($result));
        rename($tmp, self::cacheFile());
    }

    public static function isRunning(): bool
    {
        clearstatcache(true, self::lockFile());

        return is_file(self::lockFile()) && (time() - filemtime(self::lockFile())) < self::LOCK_TTL;
    }

    public static function acquireLock(): bool
    {
        if (is_file(self::lockFile()) && ! self::isRunning()) {
            @unlink(self::lockFile());
        }
        $fh = @fopen(self::lockFile(), 'x');
        if ($fh === false) {
            return false;
        }
        fwrite($fh, json_encode(['started_at' => date('c'), 'pid' => getmypid()]));
        fclose($fh);

        return true;
    }

    public static function releaseLock(): void
    {
        @unlink(self::lockFile());
    }

    /** @return array{ok: bool, error: string, finished_at: string}|null the last attempt */
    public static function lastAttempt(): ?array
    {
        $d = is_file(self::lastFile()) ? json_decode((string) file_get_contents(self::lastFile()), true) : null;

        return is_array($d) ? $d : null;
    }

    /**
     * One full run with the lock held (the caller took it; it is released here), the result saved only on success so
     * a failed run keeps the old one. Logged to the security log.
     *
     * @param array|null $actor ['user_id', 'username', 'role'] for a manual run
     *
     * @return array{ok: bool, error: string}
     */
    public static function run(?array $actor = null, ?callable $cluster = null, ?callable $validity = null, array $o = []): array
    {
        $ok    = false;
        $error = '';
        try {
            if (ENVIRONMENT !== 'testing') {
                @set_time_limit(0);
            }
            $result = self::compute($cluster ?? [self::class, 'mlCluster'], $validity ?? [self::class, 'mlValidity'], $o);
            if (($result['status'] ?? '') === 'ok') {
                self::save($result);
                $ok = true;
            } else {
                $error = (string) ($result['message'] ?? 'Nothing to validate.');
            }
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 300);
        } finally {
            self::releaseLock();
        }
        @file_put_contents(self::lastFile(), json_encode(['ok' => $ok, 'error' => $error, 'finished_at' => self::now()]));
        SecurityLogModel::log($ok ? 'dss_validation' : 'dss_validation_failed', $actor ?? ['user_id' => null, 'username' => 'system', 'role' => 'System'], $ok ? 'DSS validation run' : $error);

        return ['ok' => $ok, 'error' => $error];
    }

    /** Fingerprint of everything the validation reads, to tell when a cached result is out of date. */
    public static function signature(): string
    {
        $db   = db_connect();
        $one  = static fn (string $sql) => $db->query($sql)->getRowArray();
        $parts = [
            $one('SELECT COUNT(*) a, COALESCE(SUM(quantity_sold),0) b, COALESCE(MAX(sales_item_id),0) c, COALESCE(SUM(is_bulk),0) d FROM sales_item'),
            $one('SELECT COUNT(*) a, COUNT(voided_at) b FROM sales_transaction'),
            RealSales::settings(),
            $db->table('dss_parameters')->get()->getRowArray(),
            $one('SELECT COUNT(*) a, COALESCE(SUM(unit_cost),0) b, COALESCE(SUM(selling_price),0) c, COALESCE(SUM(supplier_min_qty),0) d, COALESCE(SUM(is_active),0) e FROM products'),
            $one('SELECT COALESCE(SUM(lead_time_days),0) a, COUNT(*) b FROM suppliers'),
            $one('SELECT COALESCE(MAX(computation_id),0) a FROM pdss_computation'),
        ];

        return md5(json_encode($parts));
    }

    /**
     * What the page needs: the cached result (or null), whether it is out of date, whether a run is going.
     *
     * @return array{result: array|null, stale: bool, running: bool, last: array|null}
     */
    public static function status(): array
    {
        $result = self::load();

        return [
            'result'  => $result,
            'stale'   => $result !== null && ($result['signature'] ?? '') !== self::signature(),
            'running' => self::isRunning(),
            'last'    => self::lastAttempt(),
        ];
    }

    // ------------------------------------------------------------------ CSV

    /** Every validation table, one CSV: assumptions, then per scenario the summary, the tests, Monte Carlo and per-item rows. */
    public static function csv(array $result): string
    {
        $fh  = fopen('php://temp', 'r+');
        $put = static function (array $row) use ($fh): void {
            fputcsv($fh, array_map(static fn ($c) => is_string($c) ? SupplierTrend::safe($c) : $c, $row), ',', '"', '');
        };
        $pct = static fn (?float $x): string => $x === null ? '' : number_format($x * 100, 1, '.', '');
        $num = static fn ($x, int $d = 2): string => $x === null ? '' : number_format((float) $x, $d, '.', '');
        $cnt = static fn ($x): string => abs((float) $x - round((float) $x)) < 0.05 ? (string) (int) round((float) $x) : number_format((float) $x, 1, '.', '');

        $put(['DSS validation', 'Run ' . ($result['generated_at'] ?? ''), 'History ends ' . ($result['history_end'] ?? '')]);
        $put(['Assumptions']);
        foreach ($result['assumptions'] as $a) {
            $put([$a]);
        }

        foreach (self::SCENARIOS as $key => $label) {
            $sum = self::summary($result['scenarios'][$key]);
            $put([]);
            $put(['Scenario: ' . $label . ' (neither scenario is primary)']);
            $put(self::CSV_SUMMARY_HEADER);
            foreach ($sum['groups'] as $holdout => $classes) {
                foreach ($classes as $class => $row) {
                    foreach ($row['variants'] as $variant => $t) {
                        $put([$label, $holdout, $class, self::VARIANTS[$variant], $t['items'], $cnt($t['stockoutDays']), $cnt($t['demand']), $cnt($t['lost']), $num($t['lostPesos']), $pct($t['fill']), $pct($t['csl']), $class === 'All' ? '' : (int) (self::TARGETS[$class] * 100), $cnt($t['orders']), $num($t['avgStock']), $num($t['ordering']), $num($t['holding']), $num($t['total']), $num($t['shortage']), $num($t['totalWithShortage'])]);
                    }
                }
            }
            $put([]);
            $put(self::CSV_TEST_HEADER);
            foreach ($sum['tests'] as $t) {
                $put([$label, $t['holdout'], $t['low'], $t['measure'], $t['n'], $t['aLower'], $t['aHigher'], $t['tied'], $t['p'] === null ? 'n/a' : number_format($t['p'], 4, '.', '')]);
            }
            $put([]);
            $put(self::CSV_MC_HEADER);
            foreach ($sum['groups'] as $holdout => $classes) {
                foreach ($classes as $class => $row) {
                    if (isset($row['mc'])) {
                        $put([$label, $holdout, $class, $row['items'], $result['assumptions'] ? self::RUNS : '', $pct($row['mc']['csl']), $class === 'All' ? '' : (int) (self::TARGETS[$class] * 100), $pct($row['mc']['fill'])]);
                    }
                }
            }
            $put([]);
            $put(self::CSV_ITEM_HEADER);
            foreach ($result['scenarios'][$key] as $year => $h) {
                foreach ($h['items'] as $i) {
                    foreach (self::VARIANTS as $variant => $vl) {
                        $m = $i['v'][$variant];
                        $put([$label, $year, $i['id'], $i['name'], $i['size'], $i['class'], $i['lead'], $i['ss'], $i['rop'], $i['eoq'], $i['qty'], $num($i['yearly']), $vl, $cnt($m['stockoutDays']), $cnt($m['demand']), $cnt($m['lost']), $num($m['shortage']), $cnt($m['orders']), $num($m['avgStock']), $num($m['ordering']), $num($m['holding']), $num($m['total']), $num($m['totalWithShortage']), $cnt($m['cycles']), $cnt($m['shortCycles']), $variant === 'system' ? $pct($i['mc']['csl']) : '', $variant === 'system' ? $pct($i['mc']['fill']) : '']);
                    }
                }
            }
        }

        if (! empty($result['kmeans']['scores'])) {
            $put([]);
            $put(['K-Means cluster validity (saved features of the latest DSS run)']);
            $put(['K', 'silhouette', 'Davies-Bouldin', 'Calinski-Harabasz', 'stability ARI mean (10 seeds)', 'stability ARI min']);
            foreach ($result['kmeans']['scores'] as $s) {
                $put([$s['k'], $s['silhouette'], $s['davies_bouldin'], $s['calinski_harabasz'], $s['ari_mean'], $s['ari_min']]);
            }
        }

        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return "\xEF\xBB\xBF" . $csv;
    }
}
