<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * SAMPLE sales, prepared by the researchers, for the days after the official history ends ("Official history ends",
 * e.g. Jul 29, 2026) up to a fixed end date (DEFAULT_TO, Nov 30, 2026; `--sample-to` overrides it). The panel asked
 * for sales AND purchases for those months; everything the system holds after the official history is team test
 * data, and the owner has not started real use yet. Loaded and removed TOGETHER with the sample purchase history
 * by `php spark sample-purchases load|remove` (App\Libraries\SamplePurchases), in one transaction.
 *
 * The method (B-median), per item size (products.item_id), all from the OFFICIAL sales (not voided, on or before the
 * end date), bulk lines left out:
 *
 *   sizes      active sizes with a real main supplier (never a sample supplier) and a selling price, sold (not in
 *              bulk) between Jan 1 of the end date's year and the end date. Only these continue.
 *   rate       the size's units sold in that stretch / its number of days (Jan 1 - Jul 29: 210 days).
 *   season     a shop-wide index per calendar month: for each of the 3 years before, that month's units / that
 *              year's average month over the same months as the stretch (Jan - Jul); the MEDIAN of the 3.
 *   units      rate x the month's days in the sample period x the month's index, made a whole number by a seeded
 *              toss on the fraction (so the expected total is kept).
 *   days       a day is a selling day by a seeded toss with the real chance for its weekday (2023 - end: Sundays
 *              almost never, Saturdays about half), scaled to how often the shop sold in the end date's year. Each
 *              unit goes to one of the month's selling days, weighted by that weekday's units per selling day.
 *   receipts   one per selling day at 12:00 (like the official history), receipt_no SS-00001..., lines at the size's
 *              CURRENT selling price, credited to its main supplier at load time (kept on the line).
 *
 * Every random choice is a hash of (SEED, VERSION, what is being decided): the same official sales give identical
 * rows every time. Stored in sample_sales / sample_sale_lines (never sales_transaction / sales_item / inventory_log),
 * read ONLY by Sales & Demand Trends > Suppliers, always labelled "Sample", never added to a real total.
 */
final class SampleSales
{
    public const VERSION = 1;
    public const SEED    = 2026;

    public const SALES  = 'sample_sales';
    public const LINES  = 'sample_sale_lines';
    public const PREFIX = 'SS-';

    /** The fixed end of the sample period (the panel's request); `--sample-to` overrides it. */
    public const DEFAULT_TO = '2026-11-30';

    /** How many years before the end date's year the seasonal index and the weekday pattern look at. */
    public const BASE_YEARS = 3;

    public const SALE_TIME = '12:00:00';

    // ---------------------------------------------------------------- small helpers

    /** A number in [0, 1) from the seed, the version and what is being decided. */
    public static function random(int $seed, string $key): float
    {
        return hexdec(substr(hash('sha256', 'sales|' . $seed . '|' . self::VERSION . '|' . $key), 0, 8)) / 4294967296;
    }

    private static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400);
    }

    /** 1 = Monday ... 7 = Sunday. */
    private static function weekday(string $date): int
    {
        return (int) gmdate('N', strtotime($date . ' 00:00:00 UTC'));
    }

    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 1.0;
        }

        return $n % 2 === 1 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    public static function tablesExist(?BaseConnection $db = null): bool
    {
        $db ??= db_connect();

        return $db->tableExists(self::SALES) && $db->tableExists(self::LINES);
    }

    // ---------------------------------------------------------------- the plan (pure: no database)

    /**
     * Builds the sample sales. Pure and deterministic.
     *
     * @param list<array{date: string, item_id: string, qty: int, bulk: bool}>                                $sales     official sales lines (not voided, on or before $end)
     * @param array<string, array{supplier_id: ?string, selling_price: ?float, is_active: bool}>              $products  by item_id
     * @param array<string, array{is_sample: bool}>                                                          $suppliers by supplier_id
     *
     * @return array{sales: list<array{receipt_no: string, date: string, lines: list<array{item_id: string, supplier_id: string, quantity: int, selling_price: string}>}>,
     *               skipped: array<string, array{sizes: int, units: int, items: list<string>}>, index: array<string, float>, sizes: int, end: string, to: string}
     */
    public static function plan(array $sales, array $products, array $suppliers, string $end, string $to, int $seed = self::SEED): array
    {
        $endY      = (int) substr($end, 0, 4);
        $endM      = (int) substr($end, 5, 2);
        $yearStart = $endY . '-01-01';
        $baseStart = ($endY - self::BASE_YEARS) . '-01-01';

        // ---- what the official sales say
        $units   = [];   // 'Y-m' => non-bulk units, every size (the shop-wide season)
        $sizeU   = [];   // item_id => non-bulk units from Jan 1 of the end year to the end date
        $dayU    = [];   // date => non-bulk units (selling days: any official sale, bulk too)
        foreach ($sales as $s) {
            $d = (string) $s['date'];
            if ($d > $end || (int) $s['qty'] <= 0) {
                continue;
            }
            $dayU[$d] ??= 0;
            if ($s['bulk']) {
                continue;
            }
            $q = (int) $s['qty'];
            $dayU[$d] += $q;
            $units[substr($d, 0, 7)] = ($units[substr($d, 0, 7)] ?? 0) + $q;
            if ($d >= $yearStart) {
                $sizeU[(string) $s['item_id']] = ($sizeU[(string) $s['item_id']] ?? 0) + $q;
            }
        }

        // ---- the sizes that continue
        $skipped = ['unknown_item' => [], 'inactive' => [], 'no_supplier' => [], 'sample_supplier' => [], 'no_price' => []];
        $rates   = [];
        $span    = self::daysBetween($yearStart, $end) + 1;
        ksort($sizeU, SORT_STRING);
        foreach ($sizeU as $id => $q) {
            $p   = $products[$id] ?? null;
            $sid = $p['supplier_id'] ?? null;
            $reason = match (true) {
                $p === null                                                   => 'unknown_item',
                ! $p['is_active']                                             => 'inactive',
                $sid === null || $sid === '' || ! isset($suppliers[$sid])     => 'no_supplier',
                $suppliers[$sid]['is_sample']                                 => 'sample_supplier',
                ($p['selling_price'] ?? null) === null || (float) $p['selling_price'] <= 0 => 'no_price',
                default                                                       => null,
            };
            if ($reason !== null) {
                $skipped[$reason][$id] = $q;

                continue;
            }
            $rates[$id] = $q / $span;
        }

        // ---- the season: per calendar month, the median over the base years of (month / the year's average month)
        $index = [];
        for ($m = 1; $m <= 12; $m++) {
            $ratios = [];
            for ($y = $endY - self::BASE_YEARS; $y < $endY; $y++) {
                $base = 0;
                for ($k = 1; $k <= $endM; $k++) {
                    $base += $units[sprintf('%04d-%02d', $y, $k)] ?? 0;
                }
                if ($base > 0) {
                    $ratios[] = ($units[sprintf('%04d-%02d', $y, $m)] ?? 0) / ($base / $endM);
                }
            }
            $index[$m] = self::median($ratios);
        }

        // ---- the weekday pattern (base years to the end date), scaled to the end year's selling-day rate
        $cal = array_fill(1, 7, 0);
        $sel = array_fill(1, 7, 0);
        $wu  = array_fill(1, 7, 0);
        $calAll = 0; $selAll = 0; $calYear = 0; $selYear = 0;
        for ($d = $baseStart; $d <= $end; $d = self::addDays($d, 1)) {
            $w = self::weekday($d);
            $cal[$w]++;
            $calAll++;
            $isSel = isset($dayU[$d]);
            if ($d >= $yearStart) {
                $calYear++;
                $selYear += $isSel ? 1 : 0;
            }
            if ($isSel) {
                $sel[$w]++;
                $selAll++;
                $wu[$w] += $dayU[$d];
            }
        }
        $density = $selAll > 0 && $calYear > 0 ? ($selYear / $calYear) / ($selAll / $calAll) : 1.0;
        $chance  = [];
        $weight  = [];
        for ($w = 1; $w <= 7; $w++) {
            $chance[$w] = $cal[$w] > 0 ? min(1.0, $sel[$w] / $cal[$w] * $density) : 0.0;
            $weight[$w] = $sel[$w] > 0 ? $wu[$w] / $sel[$w] : 0.0;
        }

        // ---- the sample period, month by month: selling days, then each size's units onto them
        $first  = self::addDays($end, 1);
        $months = [];
        for ($d = $first; $d <= $to; $d = self::addDays($d, 1)) {
            $months[substr($d, 0, 7)][] = $d;
        }
        $byDay = []; // date => item_id => qty
        foreach ($months as $ym => $days) {
            $selling = array_values(array_filter($days, static fn ($d) => self::random($seed, "day|{$d}") < $chance[self::weekday($d)]));
            // A month with no selling day drawn: its weekdays that ever sold (never the case with real data).
            $cands = $selling !== [] ? $selling : array_values(array_filter($days, static fn ($d) => $weight[self::weekday($d)] > 0));
            $cands = $cands !== [] ? $cands : $days;
            $wts   = array_map(static fn ($d) => max($weight[self::weekday($d)], 0.000001), $cands);
            $sumW  = array_sum($wts);
            $s     = $index[(int) substr($ym, 5, 2)];
            foreach ($rates as $id => $rate) {
                $e = $rate * count($days) * $s;
                $n = (int) floor($e) + (self::random($seed, "round|{$id}|{$ym}") < $e - floor($e) ? 1 : 0);
                for ($k = 0; $k < $n; $k++) {
                    $r = self::random($seed, "unit|{$id}|{$ym}|{$k}") * $sumW;
                    $pick = $cands[count($cands) - 1];
                    foreach ($cands as $i => $d) {
                        if ($r < $wts[$i]) {
                            $pick = $d;

                            break;
                        }
                        $r -= $wts[$i];
                    }
                    $byDay[$pick][$id] = ($byDay[$pick][$id] ?? 0) + 1;
                }
            }
        }
        ksort($byDay, SORT_STRING);

        $out = [];
        foreach ($byDay as $d => $items) {
            ksort($items, SORT_STRING);
            $lines = [];
            foreach ($items as $id => $q) {
                $lines[] = ['item_id' => (string) $id, 'supplier_id' => (string) $products[$id]['supplier_id'], 'quantity' => $q,
                    'selling_price' => number_format((float) $products[$id]['selling_price'], 2, '.', '')];
            }
            $out[] = ['receipt_no' => sprintf('%s%05d', self::PREFIX, count($out) + 1), 'date' => $d, 'lines' => $lines];
        }

        $skip = [];
        foreach ($skipped as $reason => $items) {
            ksort($items, SORT_STRING);
            $skip[$reason] = ['sizes' => count($items), 'units' => array_sum($items), 'items' => array_map('strval', array_keys($items))];
        }
        $idx = [];
        foreach ($months as $ym => $_) {
            $idx[$ym] = round($index[(int) substr($ym, 5, 2)], 4);
        }

        return ['sales' => $out, 'skipped' => $skip, 'index' => $idx, 'sizes' => count($rates), 'end' => $end, 'to' => $to];
    }

    /**
     * The plan's sales as sales lines for SamplePurchases::plan(): [date, item_id, qty, bulk false, sample true].
     *
     * @return list<array{date: string, item_id: string, qty: int, bulk: bool, sample: bool}>
     */
    public static function asSalesLines(array $plan): array
    {
        $out = [];
        foreach ($plan['sales'] as $s) {
            foreach ($s['lines'] as $l) {
                $out[] = ['date' => $s['date'], 'item_id' => $l['item_id'], 'qty' => (int) $l['quantity'], 'bulk' => false, 'sample' => true];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- reading (Sales & Demand Trends > Suppliers only)

    /**
     * Every sample sale line between two dates (inclusive), like SupplierTrend::saleLines(): date, supplier (kept on
     * the line), units, cents (quantity x selling price; sample sales have no discount). Empty unless the status
     * (SamplePurchases::status()) says the sample is loaded, fresh and has sample sales.
     *
     * @return list<array{date: string, supplier: string, units: int, cents: int}>
     */
    public static function lines(string $from, string $to, array $status, ?BaseConnection $db = null): array
    {
        if (! $status['fresh'] || ($status['to'] ?? null) === null) {
            return [];
        }
        $db ??= db_connect();
        $rows = $db->table(self::LINES . ' l')
            ->select('s.sale_date, l.supplier_id, l.quantity, l.selling_price')
            ->join(self::SALES . ' s', 's.sale_id = l.sale_id')
            ->where('s.sale_date >=', $from . ' 00:00:00')
            ->where('s.sale_date <', self::addDays($to, 1) . ' 00:00:00')
            ->orderBy('s.sale_id', 'ASC')->orderBy('l.line_id', 'ASC')
            ->get()->getResultArray();

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['date' => substr((string) $r['sale_date'], 0, 10), 'supplier' => (string) $r['supplier_id'], 'units' => (int) $r['quantity'],
                'cents' => (int) round((int) $r['quantity'] * (float) $r['selling_price'] * 100)];
        }

        return $out;
    }

    /**
     * Sample units sold of the given items (null = every item), the whole sample period.
     *
     * @param list<string>|null $items
     */
    public static function unitsSold(?array $items, ?BaseConnection $db = null): int
    {
        $db ??= db_connect();
        if ($items === null) {
            return (int) ($db->table(self::LINES)->select('SUM(quantity) AS q', false)->get()->getRowArray()['q'] ?? 0);
        }
        $sold = 0;
        foreach (array_chunk($items, 500) as $chunk) {
            $sold += (int) ($db->table(self::LINES)->select('SUM(quantity) AS q', false)->whereIn('item_id', $chunk)->get()->getRowArray()['q'] ?? 0);
        }

        return $sold;
    }
}
