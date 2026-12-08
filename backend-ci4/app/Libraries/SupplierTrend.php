<?php

namespace App\Libraries;

use CodeIgniter\I18n\Time;

/**
 * Trend Analysis > Suppliers (B4): sales and purchases received per supplier, weekly / monthly / yearly.
 * Read-only. Every number is built from the same rules as Reports (App\Libraries\AccountingReports):
 *
 *  Sales      Reports' net sales. Voided sales are left out (SalesTransactionModel::notVoided()); returns are not
 *             deducted. Each sale's total_amount is shared across its lines by line amount (quantity x selling
 *             price), in centavos, with the rounding remainder on the largest line, so the lines of a sale add up
 *             exactly to its total_amount (see splitSale()). A sale goes to each item's CURRENT main supplier
 *             (products.supplier_id); no supplier, or one that no longer exists, is "No main supplier".
 *  Purchases  the Purchases Journal: Delivered orders, by received_at (or actual_delivery_date when received_at is
 *             empty), amount (shipped_quantity ?? order_quantity) x so_item.unit_price, by stock_order.supplier_id.
 *  Periods    ISO weeks (Mon-Sun) and months from AccountingReports::bucketKey() / buckets(); years here.
 *  Real data  the same window as the Projection's real sales (App\Libraries\RealSales, B5): a sale counts only if
 *             it is dated on or before "Official history ends" or on or after "Real use starts"; a Delivered order
 *             only if it was RECEIVED on such a day. Everything in between is the team's test data: hidden here,
 *             never deleted (Reports, the Journals and stock still have it). With the history end empty, all counts.
 *  Orders     start at MIN(stock_order.order_date) of the orders dated inside that window (any status). Periods that
 *             end before it have no purchase figure ("No orders recorded before ..."), not 0.
 *  Sample     when the SAMPLE sales and purchase history are loaded and still match the sales they were built from
 *             (App\Libraries\SamplePurchases::status()), sample sales (App\Libraries\SampleSales: units_ss / cents_ss,
 *             sales_ss_series) and sample receipts (units_sp / cents_sp / orders_sp, buy_sp_series) are added
 *             SEPARATELY: never into a real figure, never into the % change.
 *  Gap        the periods wholly after the last day with data (the sample end date, else "Official history ends")
 *             and before "Real use starts" are shaded on both charts: no data, not 0.
 *
 * "Today" always comes from Time::now() (Asia/Manila) or is passed in, never from date(), so Time::setTestNow()
 * freezes it. sales() / purchases() are the reusable calculations (B5 builds on sales()).
 */
class SupplierTrend
{
    /** URL value => AccountingReports group name ('year' is handled here). */
    public const GROUPS = ['w' => 'week', 'm' => 'month', 'y' => 'year'];

    public const GROUP_LABELS = ['w' => 'Weekly', 'm' => 'Monthly', 'y' => 'Yearly'];

    public const WINDOW_TEXT = ['w' => 'Last 12 weeks', 'm' => 'Last 12 months', 'y' => 'All years'];

    public const DEFAULT_GROUP = 'm';

    /** suppliers.supplier_id is VARCHAR(10): a longer ?supplier= can't be one. */
    public const SUPPLIER_ID_MAX = 10;

    public const PERIODS = 12;

    /** Given to the top 6 suppliers by all-time sales, in that order. */
    public const PALETTE = ['#4B6A3F', '#C08A2E', '#3E6A8A', '#8A5A8C', '#B5544A', '#6E9C88'];

    public const OTHER_KEY   = '_other';
    public const OTHER_NAME  = 'Other suppliers';
    public const OTHER_COLOR = '#8A8D80';
    public const NONE_KEY    = '_none';
    public const NONE_NAME   = 'No main supplier';
    public const NONE_COLOR  = '#C9C6BC';

    public const SALES_COLOR       = '#71AA60';
    public const PURCHASES_COLOR   = '#26331F';
    public const PLACEHOLDER_COLOR = '#E4E1D8';
    /** Charts never scale below this (pesos): an empty window gets a normal axis, not ₱0.015 or ₱1. */
    public const MIN_AXIS          = 1000;

    public const SALES_CAPTION     = "Grouped by each item's main supplier today. If an item's supplier changed, all its sales count under the current one. A sale's discount is shared across its items by amount.";
    /** Added to the sales chart's caption while sample sales are shown. */
    /** Short labels on a chart's shaded area (the full sentence is in the note under the chart). */
    public const GAP_LABEL       = 'No data yet';
    public const NO_ORDERS_LABEL = 'No orders yet';
    public const SALES_CAPTION_SAMPLE ='Sample (hatched): sample sales after the official history, prepared by the researchers.';
    public const PURCHASES_CAPTION = 'Delivered orders only, by the date they were received, at the price paid.';
    /** The purchases chart's caption while a sample purchase history is shown. */
    public const PURCHASES_CAPTION_SAMPLE = 'Real: delivered orders, by the date received, at the price paid. Sample (hatched): reconstructed purchase history, prepared by the researchers.';
    public const FOOTNOTE          = 'Sales are at selling price after discounts; purchases at the price paid. The difference is not profit. Order lines and supplier performance:';

    // ------------------------------------------------------------------ today and dates

    public static function today(): string
    {
        return Time::now()->toDateString();
    }

    private static function validDate(mixed $d): bool
    {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    private static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** $date moved by whole months, the day kept or cut to the end of the month (Mar 31 - 1 month = Feb 28). */
    private static function addMonthsClamped(string $date, int $months): string
    {
        $first = (new \DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify(($months >= 0 ? '+' : '') . $months . ' months');
        $day   = min((int) substr($date, 8, 2), (int) $first->format('t'));

        return $first->format('Y-m-') . sprintf('%02d', $day);
    }

    /** The first day of the period (ISO week / month / year) that $date is in. */
    public static function periodStart(string $date, string $g): string
    {
        return match ($g) {
            'w'     => AccountingReports::bucketKey($date, 'week'),
            'm'     => AccountingReports::bucketKey($date, 'month'),
            default => substr($date, 0, 4) . '-01-01',
        };
    }

    /** A period start moved by $n whole periods. */
    public static function shiftPeriod(string $start, string $g, int $n): string
    {
        return match ($g) {
            'w'     => self::addDays($start, 7 * $n),
            'm'     => self::addMonthsClamped($start, $n),
            default => self::addMonthsClamped($start, 12 * $n),
        };
    }

    public static function periodEnd(string $start, string $g): string
    {
        return self::addDays(self::shiftPeriod($start, $g, 1), -1);
    }

    /** "Sep 14 – Dec 2, 2026", "Dec 28, 2026 – Jan 3, 2027", "Dec 2, 2026". */
    public static function rangeLabel(string $from, string $to): string
    {
        $f = new \DateTimeImmutable($from);
        $t = new \DateTimeImmutable($to);
        if ($from === $to) {
            return $t->format('M j, Y');
        }
        if ($f->format('Y') !== $t->format('Y')) {
            return $f->format('M j, Y') . ' – ' . $t->format('M j, Y');
        }

        return $f->format('M j') . ' – ' . ($f->format('m') === $t->format('m') ? $t->format('j, Y') : $t->format('M j, Y'));
    }

    /** "2021 – 2026", or "2026" when both are the same year. */
    public static function yearsLabel(string $from, string $to): string
    {
        return substr($from, 0, 4) === substr($to, 0, 4) ? substr($to, 0, 4) : substr($from, 0, 4) . ' – ' . substr($to, 0, 4);
    }

    // ------------------------------------------------------------------ the URL

    /**
     * group (w|m|y, Monthly by default), end (Y-m-d or '') and supplier (an existing supplier_id, else 'all').
     *
     * @return array{group: string, end: string, supplier: string}
     */
    public static function params(array $get): array
    {
        $group = is_string($get['group'] ?? null) && isset(self::GROUPS[$get['group']]) ? $get['group'] : self::DEFAULT_GROUP;
        $end   = self::validDate($get['end'] ?? null) ? $get['end'] : '';
        $id    = is_string($get['supplier'] ?? null) ? trim($get['supplier']) : '';
        $sup   = 'all';
        // Exact match on an existing supplier_id (archived and sample ones included), through the Query Builder's
        // bound value; the PHP comparison makes it exact even where the column's collation ignores case.
        if ($id !== '' && $id !== 'all' && mb_strlen($id) <= self::SUPPLIER_ID_MAX) {
            $row = db_connect()->table('suppliers')->select('supplier_id')->where('supplier_id', $id)->get()->getRowArray();
            if ($row !== null && (string) $row['supplier_id'] === $id) {
                $sup = $id;
            }
        }

        return ['group' => $group, 'end' => $end, 'supplier' => $sup];
    }

    /** Query string for the page (tab=suppliers) or an export (no tab). The latest window has no end. */
    public static function query(array $p, bool $withTab = true): array
    {
        return array_filter([
            'tab'      => $withTab ? 'suppliers' : null,
            'group'    => $p['group'],
            'end'      => $p['end'] !== '' ? $p['end'] : null,
            'supplier' => $p['supplier'] !== 'all' ? $p['supplier'] : null,
        ], static fn ($v) => $v !== null);
    }

    public static function pageUrl(array $p): string
    {
        return site_url('admin/trend-analysis') . '?' . http_build_query(self::query($p));
    }

    public static function exportUrl(string $type, array $p): string
    {
        return site_url('admin/trend-analysis/suppliers/' . $type) . '?' . http_build_query(self::query($p, false));
    }

    // ------------------------------------------------------------------ the window

    /**
     * The 12 weeks / 12 months ending in the period of $end (today when empty or in the future), or every year from
     * the first sale to this year. The window ends today when today is in it. Before the first sale: the earliest
     * window (the one that starts in the first sale's period).
     *
     * @return array<string, mixed>
     */
    public static function window(string $g, string $end, string $today, ?string $firstSale): array
    {
        if ($g === 'y') {
            $from      = substr($firstSale ?? $today, 0, 4) . '-01-01';
            $from      = min($from, substr($today, 0, 4) . '-01-01');
            $lastStart = self::periodStart($today, 'y');
            $count     = (int) substr($today, 0, 4) - (int) substr($from, 0, 4) + 1;
        } else {
            $end = $end === '' || $end > $today ? $today : $end;
            $lastStart = self::periodStart($end, $g);
            if ($firstSale !== null && $end < $firstSale) {
                $lastStart = min(self::shiftPeriod(self::periodStart($firstSale, $g), $g, self::PERIODS - 1), self::periodStart($today, $g));
            }
            $from  = self::shiftPeriod($lastStart, $g, -(self::PERIODS - 1));
            $count = self::PERIODS;
        }
        $naturalTo = self::periodEnd($lastStart, $g);
        $to        = min($naturalTo, $today);
        $latest    = $lastStart === self::periodStart($today, $g);

        return [
            'group'      => $g,
            'from'       => $from,
            'to'         => $to,
            'count'      => $count,
            'last_start' => $lastStart,
            'partial'    => $to < $naturalTo,
            'latest'     => $latest,
            // Yearly: "2021 – 2026" (first sale year – this year); the other groupings: the dates, ending today.
            'label'      => $g === 'y' ? self::yearsLabel($from, $to) : self::rangeLabel($from, $to),
            'can_prev'   => $g !== 'y' && $firstSale !== null && $from > $firstSale,
            'can_next'   => $g !== 'y' && ! $latest,
            'prev_end'   => self::addDays($from, -1),
            'next_end'   => self::shiftPeriod($lastStart, $g, self::PERIODS),
        ];
    }

    /**
     * What the window is compared with. Weekly / Monthly: the window just before, of the same length, cut to the
     * same days when the window is still running. Yearly: this year so far against the same days last year.
     *
     * @return array{cur_from: string, cur_to: string, from: string, to: string, label: string, same_days: bool, cur_label: string}
     */
    public static function comparison(array $w, string $today): array
    {
        if ($w['group'] === 'y') {
            $curFrom = substr($today, 0, 4) . '-01-01';
            $from    = self::addMonthsClamped($curFrom, -12);
            $to      = self::addMonthsClamped($today, -12);

            return ['cur_from' => $curFrom, 'cur_to' => $today, 'from' => $from, 'to' => $to, 'label' => self::rangeLabel($from, $to), 'same_days' => true, 'cur_label' => substr($today, 0, 4) . ' so far'];
        }
        $from = self::shiftPeriod($w['from'], $w['group'], -$w['count']);
        $to   = $w['partial']
            ? ($w['group'] === 'w' ? self::addDays($w['to'], -7 * $w['count']) : self::addMonthsClamped($w['to'], -$w['count']))
            : self::addDays($w['from'], -1);

        return ['cur_from' => $w['from'], 'cur_to' => $w['to'], 'from' => $from, 'to' => $to, 'label' => self::rangeLabel($from, $to), 'same_days' => $w['partial'], 'cur_label' => ''];
    }

    /**
     * The comparison cut to REAL data: only the days that have real data in BOTH periods (a day of this period and
     * the day it is compared with, 12 months / the window length earlier). With every day real (no "Official
     * history ends", or neither range touches the gap) nothing changes. Adds:
     *   cur_ranges / prev_ranges  the matching date ranges (oldest first; empty when no day has real data in both)
     *   real_only                 the ranges were cut to the real data
     *   none                      no day has real data in both periods: the change is "—", never a %
     *   text                      what the change is compared with, e.g. "vs Jan 1 – Jul 29, 2025 (real data only)"
     * Real-only also sets label (the earlier dates) and cur_label (this period's dates).
     *
     * @return array<string, mixed>
     */
    public static function realComparison(array $cmp, array $w, array $real): array
    {
        $whole = ['cur_ranges' => [[$cmp['cur_from'], $cmp['cur_to']]], 'prev_ranges' => [[$cmp['from'], $cmp['to']]], 'real_only' => false, 'none' => false,
            'text' => 'vs ' . $cmp['label'] . ($cmp['same_days'] ? ' (same days)' : '')];
        $curR  = self::realRanges($cmp['cur_from'], $cmp['cur_to'], $real);
        $prevR = self::realRanges($cmp['from'], $cmp['to'], $real);
        if ($curR === [[$cmp['cur_from'], $cmp['cur_to']]] && $prevR === [[$cmp['from'], $cmp['to']]]) {
            return $cmp + $whole;
        }
        // A day of this period <-> the day it is compared with. The range ends map to each other exactly.
        $back = static fn (string $d): string => $w['group'] === 'w' ? self::addDays($d, -7 * $w['count']) : self::addMonthsClamped($d, $w['group'] === 'y' ? -12 : -$w['count']);
        $fwd  = static fn (string $d): string => $w['group'] === 'w' ? self::addDays($d, 7 * $w['count']) : self::addMonthsClamped($d, $w['group'] === 'y' ? 12 : $w['count']);
        $cur  = [];
        $prev = [];
        foreach ($curR as [$a, $b]) {
            $pa = $a === $cmp['cur_from'] ? $cmp['from'] : $back($a);
            $pb = $b === $cmp['cur_to'] ? $cmp['to'] : $back($b);
            foreach ($prevR as [$c, $e]) {
                $lo = max($pa, $c);
                $hi = min($pb, $e);
                if ($lo > $hi) {
                    continue;
                }
                $ca = max($a, $lo === $pa ? $a : $fwd($lo));
                $cb = min($b, $hi === $pb ? $b : $fwd($hi));
                if ($ca <= $cb) {
                    $cur[]  = [$ca, $cb];
                    $prev[] = [$lo, $hi];
                }
            }
        }
        if ($cur === []) {
            return ['cur_ranges' => [], 'prev_ranges' => [], 'real_only' => true, 'none' => true, 'text' => 'no days with real data in both periods to compare', 'cur_label' => ''] + $cmp;
        }
        $label = static fn (array $ranges): string => implode(' and ', array_map(static fn ($r) => self::rangeLabel($r[0], $r[1]), $ranges));

        return ['cur_ranges' => $cur, 'prev_ranges' => $prev, 'real_only' => true, 'none' => false, 'label' => $label($prev), 'cur_label' => $label($cur),
            'same_days' => true, 'text' => 'vs ' . $label($prev) . ' (real data only)'] + $cmp;
    }

    /** Is $date inside one of $ranges (each [from, to], Y-m-d)? */
    private static function inRanges(string $date, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($date >= $from && $date <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The periods of the window, oldest first: key, start, end (cut to the window), chart label, full label, and
     * whether it is the period still running ("so far").
     *
     * @return list<array{key: string, start: string, end: string, short: string, label: string, so_far: bool}>
     */
    public static function periods(array $w, string $today): array
    {
        $g = $w['group'];
        if ($g === 'y') {
            $buckets = [];
            for ($y = (int) substr($w['from'], 0, 4); $y <= (int) substr($w['to'], 0, 4); $y++) {
                $key           = $y . '-01-01';
                $buckets[$key] = ['key' => $key, 'start' => max($key, $w['from']), 'end' => min($y . '-12-31', $w['to']), 'label' => (string) $y];
            }
        } else {
            $buckets = AccountingReports::buckets($w['from'], $w['to'], self::GROUPS[$g]);
        }
        $multiYear = substr($w['from'], 0, 4) !== substr($w['to'], 0, 4);

        $out = [];
        foreach ($buckets as $b) {
            $s     = new \DateTimeImmutable($b['key']);
            $out[] = [
                'key'    => $b['key'],
                'start'  => $b['start'],
                'end'    => $b['end'],
                'short'  => match ($g) {
                    'w'     => $s->format('M j'),
                    'm'     => $s->format($multiYear ? 'M Y' : 'M'),
                    default => $s->format('Y'),
                },
                'label'  => $g === 'm' ? $s->format('F Y') : ($g === 'w' ? self::rangeLabel($b['start'], $b['end']) : $b['label']),
                'so_far' => $b['start'] <= $today && $today === $b['end'] && $today < self::periodEnd($b['key'], $g),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ the data

    /**
     * Is $date (Y-m-d) inside the real-data window: on or before "Official history ends", or on or after "Real use
     * starts"? Every date counts when the history end is empty (RealSales, the same rule as RealSales::isReal()).
     */
    public static function isRealDate(string $date, array $real): bool
    {
        return $real['end'] === null || $date <= $real['end'] || ($real['start'] !== null && $date >= $real['start']);
    }

    /**
     * The parts of $from..$to inside the real-data window, oldest first (none, one or two ranges).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function realRanges(string $from, string $to, array $real): array
    {
        if ($real['end'] === null) {
            return [[$from, $to]];
        }
        $out = [];
        if ($from <= $real['end']) {
            $out[] = [$from, min($to, $real['end'])];
        }
        if ($real['start'] !== null && $real['start'] <= $to) {
            $out[] = [max($from, $real['start']), $to];
        }

        return $out;
    }

    /** MIN(sale_date) of the real sales (not voided, inside the real-data window), as Y-m-d, or null. */
    public static function firstSale(?array $real = null): ?string
    {
        $row = RealSales::apply(db_connect()->table('sales_transaction')->select('MIN(sale_date) AS d', false), null, $real ?? RealSales::settings())
            ->get()->getRowArray();

        return ! empty($row['d']) ? substr((string) $row['d'], 0, 10) : null;
    }

    /**
     * MIN(stock_order.order_date), any status, of the orders dated inside the real-data window: when real orders
     * start being recorded in this database. Orders dated after "Official history ends" (and before "Real use starts")
     * are the team's test orders: never real.
     */
    public static function ordersStart(?array $real = null): ?string
    {
        $real ??= RealSales::settings();
        $builder = db_connect()->table('stock_order')->select('MIN(order_date) AS d', false);
        if ($real['end'] !== null) {
            $builder->groupStart()->where('order_date <=', $real['end']);
            if ($real['start'] !== null) {
                $builder->orWhere('order_date >=', $real['start']);
            }
            $builder->groupEnd();
        }
        $row = $builder->get()->getRowArray();

        return ! empty($row['d']) ? substr((string) $row['d'], 0, 10) : null;
    }

    /** @return array<string, array{id: string, name: string, sample: bool, archived: bool}> every supplier row */
    public static function suppliers(): array
    {
        $out = [];
        foreach (db_connect()->table('suppliers')->select('supplier_id, company_name, is_sample, is_active')->get()->getResultArray() as $s) {
            $out[(string) $s['supplier_id']] = [
                'id'       => (string) $s['supplier_id'],
                'name'     => (string) ($s['company_name'] ?? $s['supplier_id']),
                'sample'   => (int) ($s['is_sample'] ?? 0) === 1,
                'archived' => (int) ($s['is_active'] ?? 1) === 0,
            ];
        }

        return $out;
    }

    /**
     * One sale's total_amount shared across its lines by line amount, in centavos. The remainder of the rounding goes
     * on the largest line (the first of equal ones), so the shares add up exactly to the total. Lines that add up to 0
     * put the whole total on the first line.
     *
     * @param list<array{quantity_sold: mixed, selling_price: mixed}> $lines
     *
     * @return list<int> centavos per line, in the same order
     */
    public static function splitSale(float $total, array $lines): array
    {
        $totalC = (int) round($total * 100);
        if ($lines === []) {
            return [];
        }
        $weights = array_map(static fn ($l) => (int) round((float) $l['quantity_sold'] * (float) $l['selling_price'] * 100), $lines);
        $sum     = array_sum($weights);
        if ($sum <= 0) {
            $shares    = array_fill(0, count($lines), 0);
            $shares[0] = $totalC;

            return $shares;
        }
        $shares  = array_map(static fn ($w) => (int) round($totalC * $w / $sum), $weights);
        $largest = array_search(max($weights), $weights, true);
        $shares[$largest] += $totalC - array_sum($shares);

        return $shares;
    }

    /**
     * Every line of the real sales between two dates (inclusive), ONE query, with its share of the sale's total.
     * Real = not voided and inside the real-data window (RealSales::apply(): the team's test sales after "Official
     * history ends" are left out, never deleted). A sale with no lines is kept as one "No main supplier" line of 0
     * units, so the totals still match Reports for the same days.
     *
     * @return list<array{date: string, supplier: string, units: int, cents: int}>
     */
    public static function saleLines(string $from, string $to, ?array $real = null): array
    {
        $builder = db_connect()->table('sales_transaction st')
            ->select('st.sales_id, st.sale_date, st.total_amount, si.sales_item_id, si.item_id, si.quantity_sold, si.selling_price, s.supplier_id')
            ->join('sales_item si', 'si.sales_id = st.sales_id', 'left')
            ->join('products p', 'p.item_id = si.item_id', 'left')
            ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left');
        $rows = RealSales::apply($builder, 'st', $real ?? RealSales::settings())
            ->where('st.sale_date >=', $from . ' 00:00:00')
            ->where('st.sale_date <', self::addDays($to, 1) . ' 00:00:00')
            ->orderBy('st.sales_id', 'ASC')
            ->orderBy('si.sales_item_id', 'ASC')
            ->get()->getResultArray();

        $bySale = [];
        foreach ($rows as $r) {
            $bySale[$r['sales_id']][] = $r;
        }

        $out = [];
        foreach ($bySale as $lines) {
            $date = substr((string) $lines[0]['sale_date'], 0, 10);
            $real = array_values(array_filter($lines, static fn ($l) => $l['sales_item_id'] !== null));
            if ($real === []) {
                $out[] = ['date' => $date, 'supplier' => self::NONE_KEY, 'units' => 0, 'cents' => (int) round((float) $lines[0]['total_amount'] * 100)];

                continue;
            }
            foreach (self::splitSale((float) $lines[0]['total_amount'], $real) as $i => $cents) {
                $out[] = [
                    'date'     => $date,
                    'supplier' => ($real[$i]['supplier_id'] ?? '') !== '' ? (string) $real[$i]['supplier_id'] : self::NONE_KEY,
                    'units'    => (int) $real[$i]['quantity_sold'],
                    'cents'    => $cents,
                ];
            }
        }

        return $out;
    }

    /**
     * The Delivered orders received between two dates (inclusive), one grouped query: one row per order with its
     * supplier, received date, units received and amount in centavos (the Purchases Journal's rule). Only orders
     * RECEIVED inside the real-data window (isRealDate()): the team's test orders after "Official history ends" are
     * left out here (the Purchases Journal still lists them; see build()'s check).
     *
     * @return list<array{so_id: string, supplier: string, date: string, units: int, cents: int}>
     */
    public static function receivedOrders(string $from, string $to, ?array $real = null): array
    {
        $real ??= RealSales::settings();
        $after = self::addDays($to, 1);
        $rows  = db_connect()->table('stock_order so')
            ->select('so.so_id, so.supplier_id, so.received_at, so.actual_delivery_date, SUM(COALESCE(si.shipped_quantity, si.order_quantity) * si.unit_price) AS amount, SUM(COALESCE(si.shipped_quantity, si.order_quantity)) AS units', false)
            ->join('so_item si', 'si.so_id = so.so_id', 'left')
            ->where('so.status', 'Delivered')
            ->groupStart()
                ->groupStart()->where('so.received_at >=', $from . ' 00:00:00')->where('so.received_at <', $after . ' 00:00:00')->groupEnd()
                ->orGroupStart()->where('so.received_at', null)->where('so.actual_delivery_date >=', $from)->where('so.actual_delivery_date <=', $to)->groupEnd()
            ->groupEnd()
            ->groupBy('so.so_id, so.supplier_id, so.received_at, so.actual_delivery_date')
            ->get()->getResultArray();

        $out = [];
        foreach ($rows as $r) {
            $date = substr((string) ($r['received_at'] ?: $r['actual_delivery_date']), 0, 10);
            if (! self::isRealDate($date, $real)) {
                continue;
            }
            $out[] = [
                'so_id'    => (string) $r['so_id'],
                'supplier' => ($r['supplier_id'] ?? '') !== '' ? (string) $r['supplier_id'] : self::NONE_KEY,
                'date'     => $date,
                'units'    => (int) $r['units'],
                'cents'    => (int) round((float) $r['amount'] * 100),
            ];
        }

        return $out;
    }

    /**
     * Sales per supplier per period: supplier key => period key => [units, cents]. Reusable (B5).
     *
     * @return array<string, array<string, array{units: int, cents: int}>>
     */
    public static function sales(string $from, string $to, string $g): array
    {
        $out = [];
        foreach (self::saleLines($from, $to) as $l) {
            $k = self::periodStart($l['date'], $g);
            $out[$l['supplier']][$k] ??= ['units' => 0, 'cents' => 0];
            $out[$l['supplier']][$k]['units'] += $l['units'];
            $out[$l['supplier']][$k]['cents'] += $l['cents'];
        }

        return $out;
    }

    /**
     * Purchases received per supplier per period: supplier key => period key => [units, cents, orders].
     *
     * @return array<string, array<string, array{units: int, cents: int, orders: int}>>
     */
    public static function purchases(string $from, string $to, string $g): array
    {
        $out = [];
        foreach (self::receivedOrders($from, $to) as $o) {
            $k = self::periodStart($o['date'], $g);
            $out[$o['supplier']][$k] ??= ['units' => 0, 'cents' => 0, 'orders' => 0];
            $out[$o['supplier']][$k]['units'] += $o['units'];
            $out[$o['supplier']][$k]['cents'] += $o['cents'];
            $out[$o['supplier']][$k]['orders']++;
        }

        return $out;
    }

    /**
     * Real suppliers ranked by all-time sales after discounts (each sale's total shared by line amount), ties by name:
     * the order the colours are given in, so a supplier keeps its colour in every window.
     *
     * @return list<string> supplier ids
     */
    public static function allTimeRanking(array $suppliers, ?array $real = null): array
    {
        $db      = db_connect();
        $lines   = $db->table('sales_item')->select('sales_id, SUM(quantity_sold * selling_price) AS w', false)->groupBy('sales_id')->getCompiledSelect();
        $builder = $db->table('sales_item si')
            ->select('p.supplier_id, SUM(st.total_amount * si.quantity_sold * si.selling_price / lt.w) AS v', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->join("({$lines}) lt", 'lt.sales_id = si.sales_id', 'inner', false)
            ->join('products p', 'p.item_id = si.item_id');
        $rows = RealSales::apply($builder, 'st', $real ?? RealSales::settings())
            ->where('lt.w >', 0)
            ->where('p.supplier_id IS NOT NULL', null, false)
            ->groupBy('p.supplier_id')
            ->get()->getResultArray();

        $ranked = [];
        foreach ($rows as $r) {
            $id = (string) $r['supplier_id'];
            if (isset($suppliers[$id])) {
                $ranked[] = ['id' => $id, 'v' => round((float) $r['v'], 2), 'name' => strtolower($suppliers[$id]['name'])];
            }
        }
        usort($ranked, static fn ($a, $b) => [$b['v'], $a['name'], $a['id']] <=> [$a['v'], $b['name'], $b['id']]);

        return array_column($ranked, 'id');
    }

    /** @return array<string, string> supplier id => colour (top 6 by all-time sales) */
    public static function colours(array $ranking): array
    {
        $out = [];
        foreach (array_slice($ranking, 0, count(self::PALETTE)) as $i => $id) {
            $out[$id] = self::PALETTE[$i];
        }

        return $out;
    }

    // ------------------------------------------------------------------ text

    public static function peso(int $cents): string
    {
        return '₱' . number_format($cents / 100, 2);
    }

    /** The change from $prev to $cur: ['kind' => new|none|up|down|flat, 'pct' => ?int]. */
    public static function change(int $cur, int $prev): array
    {
        if ($prev === 0) {
            return ['kind' => $cur > 0 ? 'new' : 'none', 'pct' => null];
        }
        $pct = (int) round(($cur - $prev) / $prev * 100);

        return ['kind' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat'), 'pct' => $pct];
    }

    /** "+12%", "−4%", "0%", "New" or "—". */
    public static function changeText(array $c): string
    {
        return match ($c['kind']) {
            'new'   => 'New',
            'none'  => '—',
            'up'    => '+' . $c['pct'] . '%',
            'down'  => '−' . abs($c['pct']) . '%',
            default => '0%',
        };
    }

    public static function supplierLabel(array $s): string
    {
        return $s['name'] . ($s['sample'] ? ' (Sample)' : '') . ($s['archived'] ? ' (archived)' : '');
    }

    // ------------------------------------------------------------------ everything the tab and the exports show

    /**
     * @param array{group: string, end: string, supplier: string} $p from params()
     *
     * @return array<string, mixed>
     */
    public static function build(array $p, ?string $today = null): array
    {
        $today     = $today ?? self::today();
        $g         = $p['group'];
        $real      = RealSales::settings(); // the real-data window (Official history ends / Real use starts)
        $firstSale = self::firstSale($real);
        $ordersAt  = self::ordersStart($real);
        $sampleSt  = SamplePurchases::status();
        $sampleOn  = $sampleSt['fresh'];
        $suppliers = self::suppliers();
        $w         = self::window($g, $p['end'], $today, $firstSale);
        $cmp       = self::realComparison(self::comparison($w, $today), $w, $real); // real sales only, days with real data in both
        $periods   = self::periods($w, $today);
        $ranking   = self::allTimeRanking($suppliers, $real);
        $colours   = self::colours($ranking);

        // One sales query over the window and the range it is compared with; one purchases query over the window.
        $lines    = self::saleLines(min($w['from'], $cmp['from'], $cmp['cur_from']), $w['to'], $real);
        $orders   = self::receivedOrders($w['from'], $w['to'], $real);
        $spOrders = $sampleOn ? SamplePurchases::receivedReceipts($w['from'], $w['to'], $sampleSt) : [];
        $ssLines  = $sampleOn ? SampleSales::lines($w['from'], $w['to'], $sampleSt) : [];
        $keys     = array_column($periods, 'key');
        $keyIdx   = array_flip($keys);

        $rows = [];   // supplier key => totals for the table
        $row  = static fn (): array => ['units' => 0, 'cents' => 0, 'cmp_cur' => 0, 'cmp_prev' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => [], 'last' => null, 'per' => [], 'per_in' => [],
            'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => [], 'last_sp' => null, 'per_sp' => [], 'units_ss' => 0, 'cents_ss' => 0, 'per_ss' => []];
        $tot  = $row();
        // No day with real data in both periods: "—", never a %.
        $changeOf = static fn (array $r): array => $cmp['none'] ? ['kind' => 'none', 'pct' => null] : self::change($r['cmp_cur'], $r['cmp_prev']);
        $cells = []; // supplier key => period key => units / cents sold and received, orders (the CSV)
        $cell  = ['units' => 0, 'cents' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => 0, 'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => 0, 'units_ss' => 0, 'cents_ss' => 0];

        foreach ($lines as $l) {
            $s = $l['supplier'];
            $inWindow = $l['date'] >= $w['from'] && $l['date'] <= $w['to'];
            $inCur    = self::inRanges($l['date'], $cmp['cur_ranges']);
            $inPrev   = self::inRanges($l['date'], $cmp['prev_ranges']);
            if (! $inWindow && ! $inPrev && ! $inCur) {
                continue;
            }
            $rows[$s] ??= $row();
            if ($inWindow) {
                $k = self::periodStart($l['date'], $g);
                $rows[$s]['units'] += $l['units'];
                $rows[$s]['cents'] += $l['cents'];
                $rows[$s]['per'][$k] = ($rows[$s]['per'][$k] ?? 0) + $l['cents'];
                $cells[$s][$k] ??= $cell;
                $cells[$s][$k]['units'] += $l['units'];
                $cells[$s][$k]['cents'] += $l['cents'];
                $tot['units'] += $l['units'];
                $tot['cents'] += $l['cents'];
            }
            if ($inCur) {
                $rows[$s]['cmp_cur'] += $l['cents'];
                $tot['cmp_cur']      += $l['cents'];
            }
            if ($inPrev) {
                $rows[$s]['cmp_prev'] += $l['cents'];
                $tot['cmp_prev']      += $l['cents'];
            }
        }
        foreach ($orders as $o) {
            $s = $o['supplier'];
            $k = self::periodStart($o['date'], $g);
            $rows[$s] ??= $row();
            $rows[$s]['units_in'] += $o['units'];
            $rows[$s]['cents_in'] += $o['cents'];
            $rows[$s]['orders'][$o['so_id']] = true;
            $rows[$s]['last']      = max($rows[$s]['last'] ?? '', $o['date']);
            $rows[$s]['per_in'][$k] = ($rows[$s]['per_in'][$k] ?? 0) + $o['cents'];
            $cells[$s][$k] ??= $cell;
            $cells[$s][$k]['units_in'] += $o['units'];
            $cells[$s][$k]['cents_in'] += $o['cents'];
            $cells[$s][$k]['orders']++;
            $tot['units_in'] += $o['units'];
            $tot['cents_in'] += $o['cents'];
            $tot['orders'][$o['so_id']] = true;
            $tot['last']      = max($tot['last'] ?? '', $o['date']);
        }
        // Sample receipts: their own sums, never added to a real one.
        foreach ($spOrders as $o) {
            $s = $o['supplier'];
            $k = self::periodStart($o['date'], $g);
            $rows[$s] ??= $row();
            $rows[$s]['units_sp'] += $o['units'];
            $rows[$s]['cents_sp'] += $o['cents'];
            $rows[$s]['orders_sp'][$o['so_id']] = true;
            $rows[$s]['last_sp']   = max($rows[$s]['last_sp'] ?? '', $o['date']);
            $rows[$s]['per_sp'][$k] = ($rows[$s]['per_sp'][$k] ?? 0) + $o['cents'];
            $cells[$s][$k] ??= $cell;
            $cells[$s][$k]['units_sp'] += $o['units'];
            $cells[$s][$k]['cents_sp'] += $o['cents'];
            $cells[$s][$k]['orders_sp']++;
            $tot['units_sp'] += $o['units'];
            $tot['cents_sp'] += $o['cents'];
            $tot['orders_sp'][$o['so_id']] = true;
            $tot['last_sp']   = max($tot['last_sp'] ?? '', $o['date']);
        }
        // Sample sales: their own sums too, never added to a real one (and never in the % change).
        foreach ($ssLines as $l) {
            $s = $l['supplier'];
            $k = self::periodStart($l['date'], $g);
            $rows[$s] ??= $row();
            $rows[$s]['units_ss'] += $l['units'];
            $rows[$s]['cents_ss'] += $l['cents'];
            $rows[$s]['per_ss'][$k] = ($rows[$s]['per_ss'][$k] ?? 0) + $l['cents'];
            $cells[$s][$k] ??= $cell;
            $cells[$s][$k]['units_ss'] += $l['units'];
            $cells[$s][$k]['cents_ss'] += $l['cents'];
            $tot['units_ss'] += $l['units'];
            $tot['cents_ss'] += $l['cents'];
        }

        $meta = static function (string $key) use ($suppliers, $colours): array {
            if ($key === self::NONE_KEY) {
                return ['key' => $key, 'id' => null, 'name' => self::NONE_NAME, 'sample' => false, 'archived' => false, 'color' => self::NONE_COLOR, 'series' => self::NONE_KEY];
            }
            // Purchases from a supplier_id that is no longer in suppliers (sales already go to No main supplier).
            $s = $suppliers[$key] ?? ['id' => $key, 'name' => 'Unknown supplier (' . $key . ')', 'sample' => false, 'archived' => false];

            return ['key' => $key, 'id' => $key, 'name' => $s['name'], 'sample' => $s['sample'], 'archived' => $s['archived'],
                'color' => $colours[$key] ?? self::OTHER_COLOR, 'series' => isset($colours[$key]) ? $key : self::OTHER_KEY];
        };

        // ---- the table: every supplier with sales or purchases (real or sample) in the window
        $table = [];
        foreach ($rows as $key => $r) {
            if ($r['cents'] === 0 && $r['units'] === 0 && $r['cents_in'] === 0 && $r['orders'] === [] && $r['orders_sp'] === [] && $r['units_ss'] === 0 && $r['cents_ss'] === 0) {
                continue;
            }
            $table[] = $meta((string) $key) + [
                'units'       => $r['units'],
                'cents'       => $r['cents'],
                'share'       => $tot['cents'] > 0 ? $r['cents'] / $tot['cents'] * 100 : null,
                'change'      => $changeOf($r),
                'units_in'    => $r['units_in'],
                'cents_in'    => $r['cents_in'],
                'orders'      => count($r['orders']),
                'last'        => $r['last'],
                'per'         => $r['per'],
                'per_in'      => $r['per_in'],
                'units_sp'    => $r['units_sp'],
                'cents_sp'    => $r['cents_sp'],
                'orders_sp'   => count($r['orders_sp']),
                'last_sp'     => $r['last_sp'],
                'per_sp'      => $r['per_sp'],
                'units_ss'    => $r['units_ss'],
                'cents_ss'    => $r['cents_ss'],
                'per_ss'      => $r['per_ss'],
            ];
        }
        usort($table, static fn ($a, $b) => [$a['key'] === self::NONE_KEY, $b['cents'], $b['cents_ss'], $b['cents_in'], $b['cents_sp'], strtolower($a['name'])]
            <=> [$b['key'] === self::NONE_KEY, $a['cents'], $a['cents_ss'], $a['cents_in'], $a['cents_sp'], strtolower($b['name'])]);

        // ---- shading. The GAP: after the last day with data (the sample end date when a sample is shown, else
        // "Official history ends") and before "Real use starts" (open while it is empty): no data, never ₱0, on both
        // charts. The purchases chart without a sample also shades the periods that end before the first real order.
        $fmt      = static fn (string $d): string => (new \DateTimeImmutable($d))->format('M j, Y');
        $coverEnd = $real['end'] !== null ? ($sampleOn ? $sampleSt['to'] : $real['end']) : null;
        $gapEnd   = $real['start'] !== null ? self::addDays($real['start'], -1) : null;
        $salesShaded = [];
        $shaded      = [];
        foreach ($periods as $i => $per) {
            $salesShaded[$i] = $coverEnd !== null && $per['start'] > $coverEnd && ($gapEnd === null || $per['end'] <= $gapEnd);
            $shaded[$i]      = $salesShaded[$i] || (! $sampleOn && ($ordersAt === null || $per['end'] < $ordersAt));
        }
        $noOrdersText = $ordersAt === null ? 'No orders recorded yet' : 'No orders recorded before ' . $fmt($ordersAt);
        $gapText      = $coverEnd === null ? '' : ($real['start'] === null
            ? 'No data after ' . $fmt($coverEnd) . ' — real use not started'
            : 'No data between ' . $fmt($coverEnd) . ' and ' . $fmt($real['start']) . ' — real use starts ' . $fmt($real['start']));
        // Without a sample, the gap is inside "no orders recorded" unless real orders were recorded before the gap.
        $shadeText = $sampleOn || ($coverEnd !== null && $ordersAt !== null && $ordersAt <= $coverEnd) ? $gapText : $noOrdersText;
        $runs = static function (array $flags): array {
            $out = [];
            foreach ($flags as $i => $on) {
                if (! $on) {
                    continue;
                }
                if ($out !== [] && $out[count($out) - 1][1] === $i - 1) {
                    $out[count($out) - 1][1] = $i;
                } else {
                    $out[] = [$i, $i];
                }
            }

            return $out;
        };

        // ---- chart series (top 6 by all-time sales, then Other suppliers, then No main supplier)
        $order = array_merge(array_keys($colours), [self::OTHER_KEY, self::NONE_KEY]);
        $salesSeries = [];
        $buySeries   = [];
        $spSeries    = [];
        $ssSeries    = [];
        foreach ($table as $r) {
            $sk = $r['series'];
            foreach ($r['per'] as $k => $c) {
                if (isset($keyIdx[$k])) {
                    $salesSeries[$sk][$keyIdx[$k]] = ($salesSeries[$sk][$keyIdx[$k]] ?? 0) + $c;
                }
            }
            foreach ($r['per_ss'] as $k => $c) {
                if (isset($keyIdx[$k])) {
                    $ssSeries[$sk][$keyIdx[$k]] = ($ssSeries[$sk][$keyIdx[$k]] ?? 0) + $c;
                }
            }
            foreach ($r['per_in'] as $k => $c) {
                if (isset($keyIdx[$k]) && $sk !== self::NONE_KEY) {
                    $buySeries[$sk][$keyIdx[$k]] = ($buySeries[$sk][$keyIdx[$k]] ?? 0) + $c;
                }
            }
            foreach ($r['per_sp'] as $k => $c) {
                if (isset($keyIdx[$k]) && $sk !== self::NONE_KEY) {
                    $spSeries[$sk][$keyIdx[$k]] = ($spSeries[$sk][$keyIdx[$k]] ?? 0) + $c;
                }
            }
        }
        $series = static function (array $data, array $shade) use ($order, $meta, $periods): array {
            $out = [];
            foreach ($order as $sk) {
                if (! isset($data[$sk]) || array_sum($data[$sk]) === 0) {
                    continue;
                }
                $m = match ($sk) {
                    self::OTHER_KEY => ['name' => self::OTHER_NAME, 'color' => self::OTHER_COLOR, 'sample' => false, 'archived' => false],
                    self::NONE_KEY  => ['name' => self::NONE_NAME, 'color' => self::NONE_COLOR, 'sample' => false, 'archived' => false],
                    default         => $meta($sk),
                };
                $values = [];
                foreach (array_keys($periods) as $i) {
                    $values[] = $shade[$i] ? null : round(($data[$sk][$i] ?? 0) / 100, 2);
                }
                $out[] = ['key' => $sk, 'name' => $m['name'], 'color' => $m['color'], 'sample' => $m['sample'], 'archived' => $m['archived'], 'values' => $values];
            }

            return $out;
        };

        // ---- one supplier: sales vs purchases received, per period
        $single = null;
        if ($p['supplier'] !== 'all') {
            $m     = $meta($p['supplier']);
            $r     = $rows[$p['supplier']] ?? $row();
            $sales = [];
            $salesSs = [];
            $buys  = [];
            $spBuys = [];
            foreach ($keys as $i => $k) {
                $sales[]   = $salesShaded[$i] ? null : round(($r['per'][$k] ?? 0) / 100, 2);
                $salesSs[] = $salesShaded[$i] ? null : round(($r['per_ss'][$k] ?? 0) / 100, 2);
                $buys[]    = $shaded[$i] ? null : round(($r['per_in'][$k] ?? 0) / 100, 2);
                $spBuys[]  = $shaded[$i] ? null : round(($r['per_sp'][$k] ?? 0) / 100, 2);
            }
            $single = $m + ['sales' => $sales, 'sales_ss' => $salesSs, 'purchases' => $buys, 'purchases_sp' => $spBuys, 'cents' => $r['cents'], 'cents_in' => $r['cents_in'], 'units' => $r['units'], 'units_in' => $r['units_in'], 'orders' => count($r['orders']),
                'cents_sp' => $r['cents_sp'], 'units_sp' => $r['units_sp'], 'orders_sp' => count($r['orders_sp']), 'cents_ss' => $r['cents_ss'], 'units_ss' => $r['units_ss']];
        }

        // ---- cards
        // Top supplier: the real supplier with the highest REAL sales in the window; equal sales go to the name A-Z.
        // A window with no real sales: the one with the highest SAMPLE sales, labelled "(Sample)" (from_sample).
        $pick = static function (string $field) use ($table): ?array {
            $candidates = array_values(array_filter($table, static fn ($r) => $r['id'] !== null && ! $r['sample'] && $r[$field] > 0));
            usort($candidates, static fn ($a, $b) => [$b[$field], strtolower($a['name'])] <=> [$a[$field], strtolower($b['name'])]);

            return $candidates[0] ?? null;
        };
        $top = $pick('cents');
        if ($top !== null) {
            $top['from_sample'] = false;
        } elseif ($sampleOn && ($top = $pick('cents_ss')) !== null) {
            $top['from_sample'] = true;
            $top['share']       = $tot['cents_ss'] > 0 ? $top['cents_ss'] / $tot['cents_ss'] * 100 : null;
        }
        $none = 0;
        foreach ($table as $r) {
            if ($r['key'] === self::NONE_KEY) {
                $none = $r['cents'];
            }
        }

        // ---- the supplier picker: every supplier with real sales or real purchases in the data (test orders left out)
        $options = [];
        $bought  = [];
        foreach (db_connect()->table('stock_order')->select('supplier_id, received_at, actual_delivery_date')->where('status', 'Delivered')->get()->getResultArray() as $o) {
            if (self::isRealDate(substr((string) ($o['received_at'] ?: $o['actual_delivery_date']), 0, 10), $real)) {
                $bought[] = (string) $o['supplier_id'];
            }
        }
        foreach (array_unique(array_merge($ranking, $bought, $p['supplier'] !== 'all' ? [$p['supplier']] : [])) as $id) {
            if (isset($suppliers[$id])) {
                $options[$id] = self::supplierLabel($suppliers[$id]);
            }
        }
        natcasesort($options);

        $soFar = -1;
        foreach ($periods as $i => $per) {
            if ($per['so_far']) {
                $soFar = $i;
            }
        }
        $shadeRuns      = $runs($shaded);
        $salesShadeRuns = $runs($salesShaded);

        // ---- the check: real purchases here = the Purchases Journal for the same days INSIDE the real-data window
        // (the Journal still lists the test orders after "Official history ends"; they are not real purchases here).
        $journalCents = 0;
        foreach (self::realRanges($w['from'], $w['to'], $real) as [$from, $to]) {
            $journalCents += (int) round(AccountingReports::purchasesJournal($from, $to)['total']['amount'] * 100);
        }
        $journalMatch = $journalCents === $tot['cents_in'];
        $excluded     = $sampleOn ? ' (sample excluded).' : '.';
        $journalText  = ! $journalMatch
            ? 'Real purchases here (' . self::peso($tot['cents_in']) . ') do not match the Purchases Journal (' . self::peso($journalCents) . ').'
            : ($real['end'] === null
                ? 'Real purchases match the Purchases Journal: ' . self::peso($journalCents) . $excluded
                : 'Real purchases match the Purchases Journal for official dates (to ' . $fmt($real['end']) . ($real['start'] !== null ? ', and from ' . $fmt($real['start']) : '') . '): '
                    . self::peso($journalCents) . '. Orders ' . ($real['start'] !== null ? 'in between' : 'after that') . ' are test orders and are not shown here' . $excluded);

        // The years of the days the change is compared with (the whole earlier range when none has real data).
        $prevYears = array_values(array_unique(array_map(static fn (string $d): string => substr($d, 0, 4),
            $cmp['prev_ranges'] !== [] ? array_merge(...$cmp['prev_ranges']) : [$cmp['from'], $cmp['to']])));

        return [
            'params'        => $p,
            'today'         => $today,
            'group'         => $g,
            'window'        => $w,
            'compare'       => $cmp,
            'periods'       => $periods,
            'so_far_index'  => $soFar,
            'real'          => $real,
            'shaded'        => array_values($shaded),
            'shade_until'   => $shadeRuns !== [] ? $shadeRuns[count($shadeRuns) - 1][1] : -1,
            'shade_from'    => $shadeRuns !== [] ? $shadeRuns[0][0] : -1,
            'shade_runs'    => $shadeRuns,
            'shade_text'    => $shadeText,
            // The short label written on the shaded area of a chart (hidden when it does not fit); the full sentence
            // (shade_text / sales_shade_text) goes in the note under the chart.
            'shade_label'   => $shadeText === $gapText ? self::GAP_LABEL : self::NO_ORDERS_LABEL,
            'sales_shade_label' => self::GAP_LABEL,
            'sales_shaded'  => array_values($salesShaded),
            'sales_shade_runs' => $salesShadeRuns,
            'sales_shade_text' => $gapText,
            'orders_start'  => $ordersAt,
            'first_sale'    => $firstSale,
            'no_orders'     => $noOrdersText,
            'sample'        => [
                'on'     => $sampleOn,
                'stale'  => $sampleSt['loaded'] && ! $sampleOn,
                'end'    => $sampleSt['end'],
                'to'     => $sampleSt['to'],
                'legend' => SamplePurchases::LEGEND,
                'sales_legend' => SamplePurchases::SALES_LEGEND,
                'note'   => $sampleOn ? SamplePurchases::note($sampleSt, $real['start']) : null,
                'stale_text' => 'The sample sales and purchase history are hidden: the official sales they were made from have changed since, or they were made by an older version. They need to be loaded again (php spark sample-purchases load).',
                // Whole sample period (first sale to the sample end date), whatever the window; this supplier's numbers in the one-supplier view.
                'stock'   => $stock = $sampleOn ? SamplePurchases::stockCheck($p['supplier'] !== 'all' ? $p['supplier'] : null, $sampleSt) : null,
                'stock_text' => $stock !== null ? SamplePurchases::stockText($stock) : null,
                'caption' => $sampleOn ? self::PURCHASES_CAPTION_SAMPLE : self::PURCHASES_CAPTION,
                'sales_caption' => $sampleOn ? self::SALES_CAPTION . ' ' . self::SALES_CAPTION_SAMPLE : self::SALES_CAPTION,
            ],
            'journal_cents' => $journalCents,
            'journal_match' => $journalMatch,
            'journal_text'  => $journalText,
            'table'         => $table,
            'cells'         => $cells,
            'total'         => [
                'units' => $tot['units'], 'cents' => $tot['cents'], 'change' => $changeOf($tot),
                'units_in' => $tot['units_in'], 'cents_in' => $tot['cents_in'], 'orders' => count($tot['orders']), 'last' => $tot['last'],
                'units_sp' => $tot['units_sp'], 'cents_sp' => $tot['cents_sp'], 'orders_sp' => count($tot['orders_sp']), 'last_sp' => $tot['last_sp'],
                'units_ss' => $tot['units_ss'], 'cents_ss' => $tot['cents_ss'],
            ],
            'top'           => $top,
            'none_cents'    => $none,
            'sales_series'  => $series($salesSeries, $salesShaded),
            'sales_ss_series' => $series($ssSeries, $salesShaded),
            'buy_series'    => $series($buySeries, $shaded),
            'buy_sp_series' => $series($spSeries, $shaded),
            'single'        => $single,
            'options'       => $options,
            'colours'       => $colours,
            // The VS column says what it compares: "vs 2025" when the earlier days are all in one year (Yearly / Monthly),
            // else "vs prev. period" (Weekly); the dates go under it.
            'vs_header'     => $g !== 'w' && count($prevYears) === 1 ? 'vs ' . $prevYears[0] : 'vs prev. period',
            'vs_sub'        => $cmp['none'] ? 'no real data in both' : $cmp['label'] . ($cmp['real_only'] ? ' (real data only)' : ($cmp['same_days'] ? ' (same days)' : '')),
            // The same, as one short line under the PDF's ranked table (its narrow column has room for the header only).
            'vs_note'       => ($g !== 'w' && count($prevYears) === 1 ? 'vs ' . $prevYears[0] : 'vs prev. period') . ': '
                . ($cmp['none'] ? 'no days with real data in both periods' : $cmp['label'] . ($cmp['real_only'] ? ', real data only' : ($cmp['same_days'] ? ', same days' : ''))),
            // The ranked table's group header over the real columns.
            'real_group'    => $real['end'] !== null && $real['start'] === null ? 'Real (official sales to ' . $fmt($real['end']) . ')' : 'Real',
        ];
    }

    // ------------------------------------------------------------------ CSV

    /**
     * A text cell that a spreadsheet would read as a formula gets a leading apostrophe: one that starts with a tab or
     * CR, or whose first non-whitespace character is = + - @ (" =HYPERLINK(...)" too).
     */
    public static function safe(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        $first = ltrim($value);

        return strpbrk($value[0], "\t\r") !== false || ($first !== '' && strpbrk($first[0], '=+-@') !== false) ? "'" . $value : $value;
    }

    public static function fileName(array $d, string $ext): string
    {
        $w = $d['window'];
        [$from, $to] = $d['group'] === 'y' ? [substr($w['from'], 0, 4), substr($w['to'], 0, 4)] : [$w['from'], $w['to']];

        return 'sales-demand-trends-suppliers-' . $d['group'] . '-' . $from . '_' . $to . '.' . $ext;
    }

    /** One row per period x supplier (the window's suppliers, or the chosen one). Plain numbers, UTF-8 with BOM. */
    public static function csv(array $d): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        // units_sold / sales are REAL sales (inside the real-data window), units / purchases / orders_received REAL
        // purchases only. The sample_* columns are the SAMPLE purchase history and SAMPLE sales (prepared by the
        // researchers), empty when none is shown. A period in the gap (no data) is empty, not 0. "sample" = a
        // sample SUPPLIER (B4).
        fputcsv($out, ['period_start', 'period_end', 'supplier', 'sample', 'archived', 'units_sold', 'sales', 'units_received', 'purchases_received', 'orders_received', 'sample_units_received', 'sample_purchases_received', 'sample_receipts_received', 'sample_units_sold', 'sample_sales']);

        $rows = $d['params']['supplier'] === 'all' ? $d['table'] : array_values(array_filter($d['table'], static fn ($r) => $r['key'] === $d['params']['supplier']));
        foreach ($d['periods'] as $i => $per) {
            foreach ($rows as $r) {
                $c = ($d['cells'][$r['key']][$per['key']] ?? []) + ['units' => 0, 'cents' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => 0, 'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => 0, 'units_ss' => 0, 'cents_ss' => 0];
                $shade = $d['shaded'][$i];
                $noSales = $d['sales_shaded'][$i];
                $noSp  = $shade || ! $d['sample']['on'];
                $noSs  = $noSales || ! $d['sample']['on'];
                fputcsv($out, [
                    $per['start'], $per['end'], self::safe($r['name']), $r['sample'] ? 'yes' : 'no', $r['archived'] ? 'yes' : 'no',
                    $noSales ? '' : $c['units'], $noSales ? '' : number_format($c['cents'] / 100, 2, '.', ''),
                    $shade ? '' : $c['units_in'], $shade ? '' : number_format($c['cents_in'] / 100, 2, '.', ''), $shade ? '' : $c['orders'],
                    $noSp ? '' : $c['units_sp'], $noSp ? '' : number_format($c['cents_sp'] / 100, 2, '.', ''), $noSp ? '' : $c['orders_sp'],
                    $noSs ? '' : $c['units_ss'], $noSs ? '' : number_format($c['cents_ss'] / 100, 2, '.', ''),
                ]);
            }
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
