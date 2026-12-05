<?php

namespace App\Libraries;

use App\Models\SalesTransactionModel;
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
 *  Orders     start at MIN(stock_order.order_date) in this database (any status). Periods that end before it
 *             have no purchase figure ("No orders recorded before ..."), not 0.
 *  Sample     when a SAMPLE purchase history is loaded and still matches the sales it was built from
 *             (App\Libraries\SamplePurchases::status()), its receipts are added SEPARATELY (units_sp / cents_sp /
 *             orders_sp, buy_sp_series): never into a real figure. Only the periods wholly between the sample's
 *             end date and the first order are then shaded (the gap).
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

    /** MIN(sale_date) of the real (not voided) sales, as Y-m-d, or null. */
    public static function firstSale(): ?string
    {
        $row = db_connect()->table('sales_transaction')->select('MIN(sale_date) AS d', false)
            ->where(SalesTransactionModel::notVoided(), null, false)->get()->getRowArray();

        return ! empty($row['d']) ? substr((string) $row['d'], 0, 10) : null;
    }

    /** MIN(stock_order.order_date), any status: when orders start being recorded in this database. */
    public static function ordersStart(): ?string
    {
        $row = db_connect()->table('stock_order')->select('MIN(order_date) AS d', false)->get()->getRowArray();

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
     * A sale with no lines is kept as one "No main supplier" line of 0 units, so the totals still match Reports.
     *
     * @return list<array{date: string, supplier: string, units: int, cents: int}>
     */
    public static function saleLines(string $from, string $to): array
    {
        $rows = db_connect()->table('sales_transaction st')
            ->select('st.sales_id, st.sale_date, st.total_amount, si.sales_item_id, si.item_id, si.quantity_sold, si.selling_price, s.supplier_id')
            ->join('sales_item si', 'si.sales_id = st.sales_id', 'left')
            ->join('products p', 'p.item_id = si.item_id', 'left')
            ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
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
     * supplier, received date, units received and amount in centavos (the Purchases Journal's rule).
     *
     * @return list<array{so_id: string, supplier: string, date: string, units: int, cents: int}>
     */
    public static function receivedOrders(string $from, string $to): array
    {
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
            $out[] = [
                'so_id'    => (string) $r['so_id'],
                'supplier' => ($r['supplier_id'] ?? '') !== '' ? (string) $r['supplier_id'] : self::NONE_KEY,
                'date'     => substr((string) ($r['received_at'] ?: $r['actual_delivery_date']), 0, 10),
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
    public static function allTimeRanking(array $suppliers): array
    {
        $db    = db_connect();
        $lines = $db->table('sales_item')->select('sales_id, SUM(quantity_sold * selling_price) AS w', false)->groupBy('sales_id')->getCompiledSelect();
        $rows  = $db->table('sales_item si')
            ->select('p.supplier_id, SUM(st.total_amount * si.quantity_sold * si.selling_price / lt.w) AS v', false)
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->join("({$lines}) lt", 'lt.sales_id = si.sales_id', 'inner', false)
            ->join('products p', 'p.item_id = si.item_id')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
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
        $firstSale = self::firstSale();
        $ordersAt  = self::ordersStart();
        $sampleSt  = SamplePurchases::status();
        $sampleOn  = $sampleSt['fresh'];
        $suppliers = self::suppliers();
        $w         = self::window($g, $p['end'], $today, $firstSale);
        $cmp       = self::comparison($w, $today);
        $periods   = self::periods($w, $today);
        $ranking   = self::allTimeRanking($suppliers);
        $colours   = self::colours($ranking);

        // One sales query over the window and the range it is compared with; one purchases query over the window.
        $lines   = self::saleLines(min($w['from'], $cmp['from'], $cmp['cur_from']), $w['to']);
        $orders  = self::receivedOrders($w['from'], $w['to']);
        $spOrders = $sampleOn ? SamplePurchases::receivedReceipts($w['from'], $w['to'], $sampleSt) : [];
        $keys    = array_column($periods, 'key');
        $keyIdx  = array_flip($keys);

        $rows = [];   // supplier key => totals for the table
        $row  = static fn (): array => ['units' => 0, 'cents' => 0, 'cmp_cur' => 0, 'cmp_prev' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => [], 'last' => null, 'per' => [], 'per_in' => [],
            'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => [], 'last_sp' => null, 'per_sp' => []];
        $tot  = $row();
        $cells = []; // supplier key => period key => units / cents sold and received, orders (the CSV)
        $cell  = ['units' => 0, 'cents' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => 0, 'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => 0];

        foreach ($lines as $l) {
            $s = $l['supplier'];
            $inWindow = $l['date'] >= $w['from'] && $l['date'] <= $w['to'];
            $inCur    = $l['date'] >= $cmp['cur_from'] && $l['date'] <= $cmp['cur_to'];
            $inPrev   = $l['date'] >= $cmp['from'] && $l['date'] <= $cmp['to'];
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

        $meta = static function (string $key) use ($suppliers, $colours): array {
            if ($key === self::NONE_KEY) {
                return ['key' => $key, 'id' => null, 'name' => self::NONE_NAME, 'sample' => false, 'archived' => false, 'color' => self::NONE_COLOR, 'series' => self::NONE_KEY];
            }
            // Purchases from a supplier_id that is no longer in suppliers (sales already go to No main supplier).
            $s = $suppliers[$key] ?? ['id' => $key, 'name' => 'Unknown supplier (' . $key . ')', 'sample' => false, 'archived' => false];

            return ['key' => $key, 'id' => $key, 'name' => $s['name'], 'sample' => $s['sample'], 'archived' => $s['archived'],
                'color' => $colours[$key] ?? self::OTHER_COLOR, 'series' => isset($colours[$key]) ? $key : self::OTHER_KEY];
        };

        // ---- the table: every supplier with sales or purchases in the window
        $table = [];
        foreach ($rows as $key => $r) {
            if ($r['cents'] === 0 && $r['units'] === 0 && $r['cents_in'] === 0 && $r['orders'] === [] && $r['orders_sp'] === []) {
                continue;
            }
            $table[] = $meta((string) $key) + [
                'units'       => $r['units'],
                'cents'       => $r['cents'],
                'share'       => $tot['cents'] > 0 ? $r['cents'] / $tot['cents'] * 100 : null,
                'change'      => self::change($r['cmp_cur'], $r['cmp_prev']),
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
            ];
        }
        usort($table, static fn ($a, $b) => [$a['key'] === self::NONE_KEY, $b['cents'], $b['cents_in'], $b['cents_sp'], strtolower($a['name'])]
            <=> [$b['key'] === self::NONE_KEY, $a['cents'], $a['cents_in'], $a['cents_sp'], strtolower($b['name'])]);

        // ---- shading: periods that end before the first order (all of them when there is no order). With a sample
        // purchase history loaded: only the periods wholly inside the gap between its end date and the first order.
        $fmt    = static fn (string $d): string => (new \DateTimeImmutable($d))->format('M j, Y');
        $gapFrom = $sampleOn ? $sampleSt['end'] : null;
        $shaded = [];
        foreach ($periods as $i => $per) {
            $shaded[$i] = $gapFrom !== null
                ? $per['start'] > $gapFrom && ($ordersAt === null || $per['end'] < $ordersAt)
                : $ordersAt === null || $per['end'] < $ordersAt;
        }
        $noOrdersText = $ordersAt === null ? 'No orders recorded yet' : 'No orders recorded before ' . $fmt($ordersAt);
        $shadeText    = $gapFrom === null ? $noOrdersText
            : ($ordersAt === null ? 'No purchase records after ' . $fmt($gapFrom) : 'No purchase records between ' . $fmt($gapFrom) . ' and ' . $fmt($ordersAt));

        // ---- chart series (top 6 by all-time sales, then Other suppliers, then No main supplier)
        $order = array_merge(array_keys($colours), [self::OTHER_KEY, self::NONE_KEY]);
        $salesSeries = [];
        $buySeries   = [];
        $spSeries    = [];
        foreach ($table as $r) {
            $sk = $r['series'];
            foreach ($r['per'] as $k => $c) {
                if (isset($keyIdx[$k])) {
                    $salesSeries[$sk][$keyIdx[$k]] = ($salesSeries[$sk][$keyIdx[$k]] ?? 0) + $c;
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
        $series = static function (array $data, bool $shade) use ($order, $meta, $periods, $shaded): array {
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
                    $values[] = $shade && $shaded[$i] ? null : round(($data[$sk][$i] ?? 0) / 100, 2);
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
            $buys  = [];
            $spBuys = [];
            foreach ($keys as $i => $k) {
                $sales[]  = round(($r['per'][$k] ?? 0) / 100, 2);
                $buys[]   = $shaded[$i] ? null : round(($r['per_in'][$k] ?? 0) / 100, 2);
                $spBuys[] = $shaded[$i] ? null : round(($r['per_sp'][$k] ?? 0) / 100, 2);
            }
            $single = $m + ['sales' => $sales, 'purchases' => $buys, 'purchases_sp' => $spBuys, 'cents' => $r['cents'], 'cents_in' => $r['cents_in'], 'units' => $r['units'], 'units_in' => $r['units_in'], 'orders' => count($r['orders']),
                'cents_sp' => $r['cents_sp'], 'units_sp' => $r['units_sp'], 'orders_sp' => count($r['orders_sp'])];
        }

        // ---- cards
        // Top supplier: the real supplier with the highest sales in the window; equal sales go to the name A-Z.
        $candidates = array_values(array_filter($table, static fn ($r) => $r['id'] !== null && ! $r['sample'] && $r['cents'] > 0));
        usort($candidates, static fn ($a, $b) => [$b['cents'], strtolower($a['name'])] <=> [$a['cents'], strtolower($b['name'])]);
        $top = $candidates[0] ?? null;
        $none = 0;
        foreach ($table as $r) {
            if ($r['key'] === self::NONE_KEY) {
                $none = $r['cents'];
            }
        }

        // ---- the supplier picker: every supplier with sales or purchases in the data
        $options = [];
        $bought  = array_column(db_connect()->table('stock_order')->distinct()->select('supplier_id')->where('status', 'Delivered')->get()->getResultArray(), 'supplier_id');
        foreach (array_unique(array_merge($ranking, array_map('strval', $bought), $p['supplier'] !== 'all' ? [$p['supplier']] : [])) as $id) {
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
        $lastShaded  = -1;
        $firstShaded = -1;
        foreach ($shaded as $i => $s) {
            if ($s) {
                $lastShaded = $i;
                $firstShaded = $firstShaded < 0 ? $i : $firstShaded;
            }
        }

        // ---- the check: real purchases here = the Purchases Journal for the same days (sample never included)
        $journalCents = (int) round(AccountingReports::purchasesJournal($w['from'], $w['to'])['total']['amount'] * 100);

        return [
            'params'        => $p,
            'today'         => $today,
            'group'         => $g,
            'window'        => $w,
            'compare'       => $cmp,
            'periods'       => $periods,
            'so_far_index'  => $soFar,
            'shaded'        => array_values($shaded),
            'shade_until'   => $lastShaded,
            'shade_from'    => $firstShaded,
            'shade_text'    => $shadeText,
            'orders_start'  => $ordersAt,
            'first_sale'    => $firstSale,
            'no_orders'     => $noOrdersText,
            'sample'        => [
                'on'     => $sampleOn,
                'stale'  => $sampleSt['loaded'] && ! $sampleOn,
                'end'    => $sampleSt['end'],
                'legend' => SamplePurchases::LEGEND,
                'note'   => sprintf(SamplePurchases::NOTE, $ordersAt === null ? '(none recorded yet)' : $fmt($ordersAt)),
                'stale_text' => 'The sample purchase history is hidden: the official sales it was reconstructed from have changed since it was made. It needs to be loaded again (php spark sample-purchases load).',
                // Whole sample period (first sale to the end date), whatever the window; this supplier's numbers in the one-supplier view.
                'stock'   => $stock = $sampleOn ? SamplePurchases::stockCheck($p['supplier'] !== 'all' ? $p['supplier'] : null, $sampleSt) : null,
                'stock_text' => $stock !== null ? SamplePurchases::stockText($stock) : null,
                'caption' => $sampleOn ? self::PURCHASES_CAPTION_SAMPLE : self::PURCHASES_CAPTION,
            ],
            'journal_cents' => $journalCents,
            'journal_match' => $journalCents === $tot['cents_in'],
            'table'         => $table,
            'cells'         => $cells,
            'total'         => [
                'units' => $tot['units'], 'cents' => $tot['cents'], 'change' => self::change($tot['cmp_cur'], $tot['cmp_prev']),
                'units_in' => $tot['units_in'], 'cents_in' => $tot['cents_in'], 'orders' => count($tot['orders']), 'last' => $tot['last'],
                'units_sp' => $tot['units_sp'], 'cents_sp' => $tot['cents_sp'], 'orders_sp' => count($tot['orders_sp']), 'last_sp' => $tot['last_sp'],
            ],
            'top'           => $top,
            'none_cents'    => $none,
            'sales_series'  => $series($salesSeries, false),
            'buy_series'    => $series($buySeries, true),
            'buy_sp_series' => $series($spSeries, true),
            'single'        => $single,
            'options'       => $options,
            'colours'       => $colours,
            'vs_header'     => $g === 'y'
                ? substr($today, 0, 4) . ' vs ' . ((int) substr($today, 0, 4) - 1) . ' (same days)'
                : 'vs prev. 12 ' . ($g === 'w' ? 'wks' : 'mos') . ($w['partial'] ? ' (same days)' : ''),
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
        // units / purchases / orders_received are REAL purchases only. The sample_* columns are the SAMPLE purchase
        // history (prepared by the researchers), empty when none is shown. "sample" = a sample SUPPLIER (B4).
        fputcsv($out, ['period_start', 'period_end', 'supplier', 'sample', 'archived', 'units_sold', 'sales', 'units_received', 'purchases_received', 'orders_received', 'sample_units_received', 'sample_purchases_received', 'sample_receipts_received']);

        $rows = $d['params']['supplier'] === 'all' ? $d['table'] : array_values(array_filter($d['table'], static fn ($r) => $r['key'] === $d['params']['supplier']));
        foreach ($d['periods'] as $i => $per) {
            foreach ($rows as $r) {
                $c = ($d['cells'][$r['key']][$per['key']] ?? []) + ['units' => 0, 'cents' => 0, 'units_in' => 0, 'cents_in' => 0, 'orders' => 0, 'units_sp' => 0, 'cents_sp' => 0, 'orders_sp' => 0];
                $shade = $d['shaded'][$i];
                $noSp  = $shade || ! $d['sample']['on'];
                fputcsv($out, [
                    $per['start'], $per['end'], self::safe($r['name']), $r['sample'] ? 'yes' : 'no', $r['archived'] ? 'yes' : 'no',
                    $c['units'], number_format($c['cents'] / 100, 2, '.', ''),
                    $shade ? '' : $c['units_in'], $shade ? '' : number_format($c['cents_in'] / 100, 2, '.', ''), $shade ? '' : $c['orders'],
                    $noSp ? '' : $c['units_sp'], $noSp ? '' : number_format($c['cents_sp'] / 100, 2, '.', ''), $noSp ? '' : $c['orders_sp'],
                ]);
            }
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
