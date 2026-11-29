<?php

namespace App\Libraries;

use App\Models\SalesTransactionModel;

/**
 * The owner's Reports: Sales Journal, Purchases Journal, Period Summary (with gross profit) for a
 * date range, and Inventory Value as of now. Read-only: every figure comes straight from
 * sales_transaction / sales_item, the Delivered stock orders and products.
 *
 *  - Sales Journal      one row per receipt, subtotals per day / week / month, a period total.
 *  - Purchases Journal  one row per Delivered stock order (by the date it was received);
 *                       amount = quantity received x unit cost, quantity received being what the
 *                       supplier shipped and the delivery added to stock (as StockOrderModel::markDelivered()).
 *  - Period Summary     the totals an accountant posts to the trial balance, gross profit
 *                       (net sales - cost of items sold) and a breakdown by day / week / month.
 *  - Inventory Value    stock x unit cost and stock x selling price, now, by category.
 *
 * Dates are the shop's (Asia/Manila, App::$appTimezone): sale_date is written in Manila time, so a
 * sale belongs to the day, week or month its sale_date says. Weeks are ISO weeks, Monday to Sunday;
 * the first and last week of a range are cut to the range.
 *
 * Cost of items sold: each sale line's unit_cost (the product's cost when it was sold, written by
 * PosCheckout). Lines sold before that was recorded (unit_cost NULL) are ESTIMATED with today's
 * margin: sale price x today's cost / today's price. A line with no usable cost (a zero cost, or no
 * product cost / price to estimate from) is counted separately and left out of gross profit, never
 * shown as 100% profit. Voided receipts are left out of everything; customer returns are not deducted
 * (no refund amount is recorded).
 *
 * PO / DR / OR numbers come from the procurement-documents work; "—" is shown when one is missing.
 */
class AccountingReports
{
    public const TYPES = [
        'sales'     => 'Sales Journal',
        'purchases' => 'Purchases Journal',
        'summary'   => 'Period Summary',
        'inventory' => 'Inventory Value',
    ];

    /** The report types that have a date range and a Group by control (Inventory Value is "as of now"). */
    public const DATED_TYPES = ['sales', 'purchases', 'summary'];

    public const GROUPS = [
        'day'   => 'Day',
        'week'  => 'Week',
        'month' => 'Month',
    ];

    /** The breakdown caption under "Breakdown by ..." for each grouping. */
    public const GROUP_CAPTIONS = [
        'day'   => 'Only days with sales are listed.',
        'week'  => 'Weeks run Monday to Sunday; the first and last are cut to your dates.',
        'month' => 'Calendar months.',
    ];

    public const SUMMARY_LABEL = 'Totals for the accountant to post to the trial balance.';

    /** The Period Summary's line labels, keyed by the summary() field they show (screen, PDF and CSV). */
    public const SUMMARY_LINES = [
        'sales'        => 'Gross sales',
        'discounts'    => 'Less: discounts',
        'net_sales'    => 'Net sales',
        'cogs'         => 'Less: cost of items sold',
        'no_cost'      => 'Less: sales with no cost (not counted)',
        'gross_profit' => 'Gross profit',
        'cash'         => 'Cash',
        'gcash'        => 'GCash',
        'purchases'    => 'Total purchases (orders received)',
        'receipts'     => 'Receipts',
        'orders'       => 'Orders received',
    ];

    public static function type(?string $type): string
    {
        return isset(self::TYPES[(string) $type]) ? (string) $type : 'sales';
    }

    /** Day, week or month from the query string: day by default and for anything else. */
    public static function group(?string $group): string
    {
        return isset(self::GROUPS[(string) $group]) ? (string) $group : 'day';
    }

    /**
     * The date range from the query string: this month by default; a bad date falls back to its default;
     * a range typed backwards is put the right way round.
     *
     * @return array{0: string, 1: string} [from, to] as Y-m-d
     */
    public static function range(?string $from, ?string $to): array
    {
        $valid = static fn (?string $d): bool => $d !== null && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int) strtotime($d)) === $d;
        $from  = $valid($from) ? $from : date('Y-m-01');
        $to    = $valid($to) ? $to : date('Y-m-t');

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /**
     * The date-range menu: each preset's dates in the shop's time (Asia/Manila), for $today.
     *
     * @return array<string, array{label: string, menu: string, from: string, to: string}>
     */
    public static function presets(?string $today = null): array
    {
        $t      = strtotime($today ?? date('Y-m-d'));
        $monday = strtotime('-' . ((int) date('N', $t) - 1) . ' days', $t);
        $last   = strtotime(date('Y-m-01', $t) . ' -1 month');

        return [
            'today'      => ['label' => 'Today', 'menu' => 'Today', 'from' => date('Y-m-d', $t), 'to' => date('Y-m-d', $t)],
            'this_week'  => ['label' => 'This week', 'menu' => 'This week (Mon–Sun)', 'from' => date('Y-m-d', $monday), 'to' => date('Y-m-d', strtotime('+6 days', $monday))],
            'this_month' => ['label' => 'This month', 'menu' => 'This month', 'from' => date('Y-m-01', $t), 'to' => date('Y-m-t', $t)],
            'last_month' => ['label' => 'Last month', 'menu' => 'Last month', 'from' => date('Y-m-01', $last), 'to' => date('Y-m-t', $last)],
            'this_year'  => ['label' => 'This year', 'menu' => 'This year', 'from' => date('Y-01-01', $t), 'to' => date('Y-12-31', $t)],
        ];
    }

    /** The date-range button's name: the preset these dates are, or "Custom range" when they were typed. */
    public static function presetLabel(string $from, string $to, ?string $today = null): string
    {
        foreach (self::presets($today) as $p) {
            if ($p['from'] === $from && $p['to'] === $to) {
                return $p['label'];
            }
        }

        return 'Custom range';
    }

    /** "Nov 1, 2026 – Nov 30, 2026" (one day: "Nov 1, 2026"), for card titles. */
    public static function periodText(string $from, string $to): string
    {
        return date('M j, Y', strtotime($from)) . ($from === $to ? '' : ' – ' . date('M j, Y', strtotime($to)));
    }

    /** The first moment after the last day of the range (sale_date is a date-time). */
    private static function after(string $to): string
    {
        return date('Y-m-d', strtotime($to . ' +1 day'));
    }

    private static function money(float $value): float
    {
        return round($value, 2);
    }

    // ------------------------------------------------------------------ day / week / month buckets

    /** The bucket a date (Y-m-d) falls in: the day itself, the Monday of its ISO week, or the 1st of its month. */
    public static function bucketKey(string $date, string $group): string
    {
        return match ($group) {
            'week'  => date('Y-m-d', strtotime('-' . ((int) date('N', strtotime($date)) - 1) . ' days', strtotime($date))),
            'month' => substr($date, 0, 7) . '-01',
            default => $date,
        };
    }

    /**
     * Every bucket of the range, oldest first, each cut to the range (the first and last week or
     * month can be shorter): key => [key, start, end, label].
     *
     * @return array<string, array{key: string, start: string, end: string, label: string}>
     */
    public static function buckets(string $from, string $to, string $group): array
    {
        $multiYear = substr($from, 0, 4) !== substr($to, 0, 4);
        $out       = [];
        $key       = self::bucketKey($from, $group);
        while ($key <= $to) {
            $next  = match ($group) {
                'week'  => date('Y-m-d', strtotime($key . ' +7 days')),
                'month' => date('Y-m-d', strtotime($key . ' +1 month')),
                default => date('Y-m-d', strtotime($key . ' +1 day')),
            };
            $start = max($key, $from);
            $end   = min(date('Y-m-d', strtotime($next . ' -1 day')), $to);
            $out[$key] = ['key' => $key, 'start' => $start, 'end' => $end, 'label' => self::bucketLabel($group, $start, $end, $multiYear)];
            $key = $next;
        }

        return $out;
    }

    /** "Nov 2, 2026" / "Nov 16 – 22" (a week; "Nov 30 – Dec 6" across months) / "November 2026". */
    private static function bucketLabel(string $group, string $start, string $end, bool $withYear): string
    {
        if ($group === 'day') {
            return date('M j, Y', strtotime($start));
        }
        if ($group === 'month') {
            return date('F Y', strtotime($start));
        }
        $s = strtotime($start);
        $e = strtotime($end);
        $y = $withYear ? ', ' . date('Y', $e) : '';
        if ($start === $end) {
            return date('M j', $s) . $y;
        }
        if (date('Y', $s) !== date('Y', $e)) {
            return date('M j, Y', $s) . ' – ' . date('M j, Y', $e);
        }

        return date('M j', $s) . ' – ' . (date('m', $s) === date('m', $e) ? date('j', $e) : date('M j', $e)) . $y;
    }

    /** A subtotal row's name: "Nov 2, 2026", "Week of Nov 16 – 22" or "November 2026". */
    public static function subtotalLabel(string $group, string $label): string
    {
        return $group === 'week' ? 'Week of ' . $label : $label;
    }

    // ------------------------------------------------------------------ helpers

    /** One receipt added to a subtotal / total bucket. */
    private static function add(array $bucket, array $row): array
    {
        $bucket['count']++;
        foreach (['gross', 'discount', 'net', 'cash', 'gcash'] as $k) {
            $bucket[$k] = self::money($bucket[$k] + $row[$k]);
        }

        return $bucket;
    }

    /** @return array<string, true> OR numbers (trimmed, lower case) that appear on more than one receipt, in any period */
    private static function duplicateOrNumbers(): array
    {
        $rows = db_connect()->table('sales_transaction')
            ->select('LOWER(TRIM(or_number)) AS k', false)
            ->where('or_number IS NOT NULL', null, false)
            ->where(SalesTransactionModel::notVoided(), null, false) // a voided duplicate is not a second use
            ->where("TRIM(or_number) <> ''", null, false)
            ->groupBy('LOWER(TRIM(or_number))', false)
            ->having('COUNT(*) > 1', null, false)
            ->get()->getResultArray();

        return array_fill_keys(array_column($rows, 'k'), true);
    }

    // ------------------------------------------------------------------ Sales Journal

    /**
     * @return array{rows: list<array>, days: list<array>, groups: list<array>, group: string, total: array}
     *         rows: one per receipt ('group' = its bucket key); days: one subtotal per day (oldest first);
     *         groups: one subtotal per day / week / month that has receipts (key, label, start, end + the sums);
     *         total: the period. A voided duplicate is listed (its 'voided' is "Voided duplicate of #XXXX") but
     *         not added to any subtotal, the period total or the receipt counts.
     */
    public static function salesJournal(string $from, string $to, string $group = 'day'): array
    {
        $group   = self::group($group);
        $builder = db_connect()->table('sales_transaction st')
            ->select('st.sales_id, st.receipt_no, st.or_number, st.sale_date, u.full_name AS cashier, st.subtotal, st.discount, st.total_amount, st.cash_amount, st.gcash_amount')
            ->join('users u', 'u.user_id = st.user_id', 'left');
        $receipts = SalesTransactionModel::withOriginalReceipt($builder, 'st')
            ->where('st.sale_date >=', $from . ' 00:00:00')
            ->where('st.sale_date <', self::after($to) . ' 00:00:00')
            ->orderBy('st.sale_date', 'ASC')
            ->orderBy('st.sales_id', 'ASC')
            ->get()->getResultArray();

        $duplicates = self::duplicateOrNumbers();
        $buckets    = self::buckets($from, $to, $group);
        $empty      = static fn (): array => ['count' => 0, 'gross' => 0.0, 'discount' => 0.0, 'net' => 0.0, 'cash' => 0.0, 'gcash' => 0.0];
        $total      = $empty();
        $days       = [];
        $groups     = [];
        $rows       = [];

        foreach ($receipts as $r) {
            $date = substr((string) $r['sale_date'], 0, 10);
            $key  = self::bucketKey($date, $group);
            $row  = [
                'receipt_no' => (string) $r['receipt_no'],
                'or_number'  => ($r['or_number'] ?? '') !== '' ? (string) $r['or_number'] : null,
                // The same OR number is on another receipt (in any period): marked "duplicate" on every one of them.
                'duplicate'  => ($r['or_number'] ?? '') !== '' && isset($duplicates[strtolower(trim((string) $r['or_number']))]),
                // Voided by `php spark sales:void-duplicate`: "Voided duplicate of #XXXX", else null.
                'voided'     => SalesTransactionModel::voidLabel($r),
                'date'       => $date,
                'group'      => $key,
                'time'       => date('g:i A', strtotime((string) $r['sale_date'])),
                'cashier'    => (string) ($r['cashier'] ?? ''),
                'gross'      => self::money((float) $r['subtotal']),
                'discount'   => self::money((float) $r['discount']),
                'net'        => self::money((float) $r['total_amount']),
                'cash'       => self::money((float) $r['cash_amount']),
                'gcash'      => self::money((float) $r['gcash_amount']),
            ];
            $rows[] = $row;

            $days[$date] ??= ['date' => $date] + $empty();
            $groups[$key] ??= $buckets[$key] + $empty();
            if ($row['voided'] === null) {
                $days[$date]  = self::add($days[$date], $row);
                $groups[$key] = self::add($groups[$key], $row);
                $total        = self::add($total, $row);
            }
        }

        return ['rows' => $rows, 'days' => array_values($days), 'groups' => array_values($groups), 'group' => $group, 'total' => $total];
    }

    // ------------------------------------------------------------------ Purchases Journal

    /**
     * @return array{rows: list<array>, groups: list<array>, group: string, total: array{count: int, amount: float}}
     *         groups: one subtotal (count, amount) per day / week / month that has orders.
     */
    public static function purchasesJournal(string $from, string $to, string $group = 'day'): array
    {
        $group = self::group($group);
        $db    = db_connect();
        $after = self::after($to);

        // Received in the range: by the received time, or (orders received before that was recorded) the delivery date.
        $orders = $db->table('stock_order so')
            ->select('so.so_id, so.po_number, so.dr_number, so.received_at, so.actual_delivery_date, s.company_name AS supplier')
            ->join('suppliers s', 's.supplier_id = so.supplier_id', 'left')
            ->where('so.status', 'Delivered')
            ->groupStart()
                ->groupStart()->where('so.received_at >=', $from . ' 00:00:00')->where('so.received_at <', $after . ' 00:00:00')->groupEnd()
                ->orGroupStart()->where('so.received_at', null)->where('so.actual_delivery_date >=', $from)->where('so.actual_delivery_date <=', $to)->groupEnd()
            ->groupEnd()
            ->get()->getResultArray();

        $lines = [];
        if ($orders !== []) {
            foreach ($db->table('so_item')->whereIn('so_id', array_column($orders, 'so_id'))->get()->getResultArray() as $l) {
                $lines[$l['so_id']][] = $l;
            }
        }

        $rows = [];
        foreach ($orders as $o) {
            $amount = 0.0;
            foreach ($lines[$o['so_id']] ?? [] as $l) {
                $amount += (float) ($l['shipped_quantity'] ?? $l['order_quantity']) * (float) $l['unit_price'];
            }
            $received = substr((string) ($o['received_at'] ?: $o['actual_delivery_date']), 0, 10);
            $rows[]   = [
                'so_id'     => (string) $o['so_id'],
                'po_number' => ($o['po_number'] ?? '') !== '' ? (string) $o['po_number'] : null,
                'dr_number' => ($o['dr_number'] ?? '') !== '' ? (string) $o['dr_number'] : null,
                'supplier'  => (string) ($o['supplier'] ?? ''),
                'received'  => $received,
                'group'     => self::bucketKey($received, $group),
                'items'     => count($lines[$o['so_id']] ?? []),
                'amount'    => self::money($amount),
            ];
        }
        usort($rows, static fn ($a, $b) => [$a['received'], $a['so_id']] <=> [$b['received'], $b['so_id']]);

        $buckets = self::buckets($from, $to, $group);
        $groups  = [];
        foreach ($rows as $r) {
            $groups[$r['group']] ??= $buckets[$r['group']] + ['count' => 0, 'amount' => 0.0];
            $groups[$r['group']]['count']++;
            $groups[$r['group']]['amount'] = self::money($groups[$r['group']]['amount'] + $r['amount']);
        }

        return [
            'rows'   => $rows,
            'groups' => array_values($groups),
            'group'  => $group,
            'total'  => ['count' => count($rows), 'amount' => self::money(array_sum(array_column($rows, 'amount')))],
        ];
    }

    // ------------------------------------------------------------------ Gross profit

    /**
     * Cost of items sold for the range, per bucket and in total. Net sales come from the receipts
     * (total_amount, so the 5% bulk and 2% set discounts are already taken off); cost from the sale lines.
     *
     *  - actual     lines with a recorded unit_cost (> 0): quantity x unit_cost
     *  - estimated  lines sold before costs were recorded (unit_cost NULL): quantity x sale price x
     *               today's cost / today's price ("today's margin")
     *  - no cost    a recorded cost of 0, or nothing to estimate from: counted separately (lines, pieces,
     *               their share of net sales) and left out of gross profit and margin
     *
     * gross profit = net sales - no-cost sales - cost of items sold; margin = gross profit / (net sales - no-cost sales).
     *
     * @return array<string, array{actual: float, estimated: float, estimated_pieces: int, no_cost_lines: int, no_cost_pieces: int, no_cost_sales: float}>
     *         bucket key => cost figures, plus '' => the period's
     */
    private static function costOfItemsSold(string $from, string $to, string $group): array
    {
        $lines = db_connect()->table('sales_item si')
            ->select('st.sales_id, st.sale_date, st.subtotal, st.total_amount, si.quantity_sold, si.selling_price, si.unit_cost, p.unit_cost AS today_cost, p.selling_price AS today_price')
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->join('products p', 'p.item_id = si.item_id', 'left')
            ->where('st.sale_date >=', $from . ' 00:00:00')
            ->where('st.sale_date <', self::after($to) . ' 00:00:00')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->get()->getResultArray();

        $empty = ['actual' => 0.0, 'estimated' => 0.0, 'estimated_pieces' => 0, 'no_cost_lines' => 0, 'no_cost_pieces' => 0, 'no_cost_sales' => 0.0];
        $out   = ['' => $empty];
        foreach ($lines as $l) {
            $key    = self::bucketKey(substr((string) $l['sale_date'], 0, 10), $group);
            $qty    = (int) $l['quantity_sold'];
            $price  = (float) $l['selling_price'];
            $cost   = $l['unit_cost'] !== null ? (float) $l['unit_cost'] : null;
            $tCost  = (float) ($l['today_cost'] ?? 0);
            $tPrice = (float) ($l['today_price'] ?? 0);
            $out[$key] ??= $empty;

            if ($cost !== null && $cost > 0) {
                $field = ['actual' => $qty * $cost];
            } elseif ($cost === null && $tCost > 0 && $tPrice > 0) {
                $field = ['estimated' => $qty * $price * $tCost / $tPrice, 'estimated_pieces' => $qty];
            } else {
                // This line's share of its receipt's net sales (the receipt's discount spread over its lines).
                $ratio = (float) $l['subtotal'] > 0 ? (float) $l['total_amount'] / (float) $l['subtotal'] : 1.0;
                $field = ['no_cost_lines' => 1, 'no_cost_pieces' => $qty, 'no_cost_sales' => $qty * $price * $ratio];
            }
            foreach (['', $key] as $k) {
                foreach ($field as $f => $v) {
                    $out[$k][$f] += $v;
                }
            }
        }
        // A receipt with no sale lines at all has no cost either: its net sales are "no cost" too.
        $bare = db_connect()->table('sales_transaction st')
            ->select('st.sale_date, st.total_amount')
            ->join('sales_item si', 'si.sales_id = st.sales_id', 'left')
            ->where('si.sales_item_id', null)
            ->where('st.sale_date >=', $from . ' 00:00:00')
            ->where('st.sale_date <', self::after($to) . ' 00:00:00')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->get()->getResultArray();
        foreach ($bare as $r) {
            $key = self::bucketKey(substr((string) $r['sale_date'], 0, 10), $group);
            $out[$key] ??= $empty;
            foreach (['', $key] as $k) {
                $out[$k]['no_cost_sales'] += (float) $r['total_amount'];
            }
        }

        foreach ($out as $k => $c) {
            foreach (['actual', 'estimated', 'no_cost_sales'] as $f) {
                $out[$k][$f] = self::money($c[$f]);
            }
        }

        return $out;
    }

    /** Gross profit and margin for a net-sales figure and its cost figures. */
    private static function profit(float $net, array $c): array
    {
        $cogs   = self::money($c['actual'] + $c['estimated']);
        $costed = self::money($net - $c['no_cost_sales']);
        $profit = self::money($costed - $cogs);

        return [
            'cogs'         => $cogs,
            'gross_profit' => $profit,
            'margin'       => $costed > 0 ? round($profit / $costed * 100, 1) : null, // percent, null when there are no costed sales
        ];
    }

    /**
     * Gross profit for the range: the period's figures and one breakdown row per bucket. Day: only days
     * with sales; week / month: every week / month of the range, empty ones as 0 (margin null, shown "—").
     *
     * @return array{net_sales: float, cogs: float, gross_profit: float, margin: ?float, actual_cost: float,
     *               estimated_cost: float, estimated_pieces: int, no_cost_lines: int, no_cost_pieces: int,
     *               no_cost_sales: float, all_estimated: bool, breakdown: list<array>, group: string}
     */
    public static function grossProfit(string $from, string $to, string $group = 'day', ?array $journal = null): array
    {
        $group   = self::group($group);
        $journal ??= self::salesJournal($from, $to, $group);
        $costs   = self::costOfItemsSold($from, $to, $group);
        $byKey   = array_column($journal['groups'], null, 'key');
        $none    = ['actual' => 0.0, 'estimated' => 0.0, 'estimated_pieces' => 0, 'no_cost_lines' => 0, 'no_cost_pieces' => 0, 'no_cost_sales' => 0.0];

        $breakdown = [];
        foreach (self::buckets($from, $to, $group) as $key => $b) {
            if ($group === 'day' && empty($byKey[$key]['count'])) {
                continue;
            }
            $net         = (float) ($byKey[$key]['net'] ?? 0);
            $breakdown[] = $b + ['receipts' => (int) ($byKey[$key]['count'] ?? 0), 'net_sales' => self::money($net)]
                + self::profit($net, $costs[$key] ?? $none) + ['estimated_cost' => ($costs[$key] ?? $none)['estimated']];
        }

        $c   = $costs[''];
        $net = (float) $journal['total']['net'];

        return ['net_sales' => self::money($net)] + self::profit($net, $c) + [
            'actual_cost'      => $c['actual'],
            'estimated_cost'   => $c['estimated'],
            'estimated_pieces' => $c['estimated_pieces'],
            'no_cost_lines'    => $c['no_cost_lines'],
            'no_cost_pieces'   => $c['no_cost_pieces'],
            'no_cost_sales'    => $c['no_cost_sales'],
            'all_estimated'    => $c['estimated'] > 0 && $c['actual'] == 0.0,
            'breakdown'        => $breakdown,
            'group'            => $group,
        ];
    }

    /** The note under gross profit: how much of the cost is estimated (null when none is). */
    public static function estimatedNote(array $s): ?string
    {
        if ($s['estimated_cost'] <= 0) {
            return null;
        }
        $pieces = number_format($s['estimated_pieces']) . ' item' . ($s['estimated_pieces'] === 1 ? '' : 's');
        $why    = "{$pieces} sold before costs were recorded; today's margin is used";

        return ($s['all_estimated']
            ? "All cost in this period is estimated ({$why})."
            : '₱' . number_format($s['estimated_cost'], 2) . " of the cost is estimated ({$why}).")
            . ' Returns are not deducted.';
    }

    /** The note for sale lines with no cost (null when there are none). */
    public static function noCostNote(array $s): ?string
    {
        if ($s['no_cost_sales'] <= 0 && $s['no_cost_lines'] === 0) {
            return null;
        }
        $items = $s['no_cost_pieces'] > 0 ? ' (' . number_format($s['no_cost_pieces']) . ' item' . ($s['no_cost_pieces'] === 1 ? '' : 's') . ')' : '';

        return '₱' . number_format($s['no_cost_sales'], 2) . " of net sales{$items} has no cost recorded and is left out of gross profit and margin. Set a unit cost in Inventory.";
    }

    /** Whether the summary shows the "Less: sales with no cost" line. */
    public static function hasNoCost(array $s): bool
    {
        return ($s['no_cost_sales'] ?? 0) > 0 || ($s['no_cost_lines'] ?? 0) > 0;
    }

    /** "40%" (whole percent), or "—" when there is nothing to divide by. */
    public static function marginText(?float $margin): string
    {
        return $margin === null ? '—' : number_format($margin, 0) . '%';
    }

    // ------------------------------------------------------------------ Period Summary

    /**
     * @return array{sales: float, discounts: float, net_sales: float, cash: float, gcash: float, purchases: float,
     *               receipts: int, orders: int, cogs: float, gross_profit: float, margin: ?float, ...}
     *         plus every grossProfit() field (breakdown, estimated / no-cost figures)
     */
    public static function summary(string $from, string $to, string $group = 'day'): array
    {
        $journal   = self::salesJournal($from, $to, $group);
        $sales     = $journal['total'];
        $purchases = self::purchasesJournal($from, $to)['total'];

        return [
            'sales'     => $sales['gross'],
            'discounts' => $sales['discount'],
            'net_sales' => $sales['net'],
            'cash'      => $sales['cash'],
            'gcash'     => $sales['gcash'],
            'purchases' => $purchases['amount'],
            'receipts'  => $sales['count'],
            'orders'    => $purchases['count'],
        ] + self::grossProfit($from, $to, $group, $journal);
    }

    // ------------------------------------------------------------------ Inventory Value

    /**
     * Inventory value as of now: active (not archived) products' current stock x unit cost and x selling
     * price, in total and by category. Out-of-stock items add nothing but are counted; archived items are
     * left out and counted (items and pieces). Only "now" is possible: stock and cost have no history.
     *
     * @return array{at_cost: float, at_price: float, difference: float, pieces: int, in_stock: int, out_of_stock: int,
     *               no_cost: int, archived_items: int, archived_pieces: int, categories: list<array>, as_of: string}
     */
    public static function inventoryValue(): array
    {
        $products = db_connect()->table('products')->select('category, unit_cost, selling_price, current_stock, is_active')->get()->getResultArray();

        $out  = ['at_cost' => 0.0, 'at_price' => 0.0, 'pieces' => 0, 'in_stock' => 0, 'out_of_stock' => 0, 'no_cost' => 0, 'archived_items' => 0, 'archived_pieces' => 0];
        $cats = [];
        foreach ($products as $p) {
            $stock = max(0, (int) $p['current_stock']);
            if ((int) ($p['is_active'] ?? 1) !== 1) {
                $out['archived_items']++;
                $out['archived_pieces'] += $stock;
                continue;
            }
            if ($stock === 0) {
                $out['out_of_stock']++;
                continue;
            }
            $out['in_stock']++;
            if ((float) $p['unit_cost'] <= 0) {
                $out['no_cost']++;
            }
            $cat = trim((string) $p['category']) !== '' ? trim((string) $p['category']) : 'Uncategorized';
            $cats[$cat] ??= ['category' => $cat, 'pieces' => 0, 'at_cost' => 0.0, 'at_price' => 0.0];
            $cats[$cat]['pieces']   += $stock;
            $cats[$cat]['at_cost']  += $stock * (float) $p['unit_cost'];
            $cats[$cat]['at_price'] += $stock * (float) $p['selling_price'];
        }
        ksort($cats, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($cats as $k => $c) {
            $cats[$k]['at_cost']  = self::money($c['at_cost']);
            $cats[$k]['at_price'] = self::money($c['at_price']);
            $out['pieces'] += $c['pieces'];
            $out['at_cost'] += $c['at_cost'];
            $out['at_price'] += $c['at_price'];
        }
        $out['at_cost']    = self::money($out['at_cost']);
        $out['at_price']   = self::money($out['at_price']);
        $out['difference'] = self::money($out['at_price'] - $out['at_cost']);

        return $out + ['categories' => array_values($cats), 'as_of' => date('Y-m-d H:i:s')];
    }

    /** "1,204 items in stock · 4 out of stock · 2 archived items (29 pieces) not counted" */
    public static function inventoryCounts(array $v): string
    {
        $plural = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
        $parts  = [
            $plural($v['in_stock'], 'item', 'items') . ' in stock',
            number_format($v['out_of_stock']) . ' out of stock',
            $plural($v['archived_items'], 'archived item', 'archived items') . ' (' . $plural($v['archived_pieces'], 'piece', 'pieces') . ') not counted',
        ];
        if ($v['no_cost'] > 0) {
            $parts[] = $plural($v['no_cost'], 'item has', 'items have') . ' no unit cost';
        }

        return implode(' · ', $parts);
    }

    // ------------------------------------------------------------------ CSV

    /** Spreadsheet formula injection guard for text a person typed. */
    private static function safe(?string $value): string
    {
        $value = (string) $value;

        return ($value !== '' && strpos('=+-@', $value[0]) !== false) ? "'" . $value : $value;
    }

    private static function num(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    /** @return list<string> the CSV's column names for a report type */
    public static function csvColumns(string $type): array
    {
        return match ($type) {
            'purchases' => ['PO No', 'DR No', 'Supplier', 'Date Received', 'Items', 'Amount'],
            'summary'   => ['Item', 'Amount'],
            'inventory' => ['Category', 'Pieces in stock', 'Value at cost', 'Value at selling price'],
            default     => ['Row', 'Receipt No', 'OR No', 'Date', 'Time', 'Cashier', 'Gross', 'Discount', 'Net', 'Cash', 'GCash'],
        };
    }

    /** @return list<string> the Period Summary CSV's breakdown columns */
    public static function breakdownColumns(string $group): array
    {
        return [['day' => 'Day', 'week' => 'Week (Mon - Sun)', 'month' => 'Month'][$group], 'From', 'To', 'Receipts', 'Net sales', 'Cost of items sold', 'Gross profit', 'Margin'];
    }

    /** "Daily subtotal" / "Weekly subtotal" / "Monthly subtotal" */
    private static function csvSubtotal(string $group): string
    {
        return ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly'][$group] . ' subtotal';
    }

    /** A bucket's CSV date cell: the day, or "2026-11-16 to 2026-11-22". */
    private static function csvBucket(array $b): string
    {
        return $b['start'] === $b['end'] ? $b['start'] : $b['start'] . ' to ' . $b['end'];
    }

    public static function csv(string $type, string $from, string $to, string $group = 'day'): string
    {
        $group = self::group($group);
        $out   = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads peso signs and accents correctly

        if ($type === 'purchases') {
            $report = self::purchasesJournal($from, $to, $group);
            fputcsv($out, self::csvColumns('purchases'));
            $byKey = array_column($report['groups'], null, 'key');
            $last  = count($report['rows']) - 1;
            foreach ($report['rows'] as $i => $r) {
                fputcsv($out, [$r['po_number'] ?? '—', $r['dr_number'] ?? '—', self::safe($r['supplier']), $r['received'], $r['items'], self::num($r['amount'])]);
                if ($i === $last || $report['rows'][$i + 1]['group'] !== $r['group']) {
                    $g = $byKey[$r['group']];
                    fputcsv($out, [self::csvSubtotal($group), '', '', self::csvBucket($g), $g['count'] . ' order' . ($g['count'] === 1 ? '' : 's'), self::num($g['amount'])]);
                }
            }
            fputcsv($out, ['Period total', '', '', '', $report['total']['count'] . ' orders', self::num($report['total']['amount'])]);
        } elseif ($type === 'summary') {
            $s = self::summary($from, $to, $group);
            fputcsv($out, ['Period Summary', $from . ' to ' . $to]);
            fputcsv($out, [self::SUMMARY_LABEL, '']);
            fputcsv($out, self::csvColumns('summary'));
            foreach (self::summaryLines($s) as [$label, $value]) {
                fputcsv($out, [$label, $value]);
            }
            foreach (array_filter([self::estimatedNote($s), self::noCostNote($s)]) as $note) {
                fputcsv($out, [$note, '']);
            }
            fputcsv($out, []);
            fputcsv($out, ['Breakdown by ' . $group]);
            fputcsv($out, self::breakdownColumns($group));
            foreach ($s['breakdown'] as $b) {
                fputcsv($out, [$b['label'], $b['start'], $b['end'], $b['receipts'], self::num($b['net_sales']), self::num($b['cogs']), self::num($b['gross_profit']), self::marginText($b['margin'])]);
            }
            fputcsv($out, ['Total', $from, $to, $s['receipts'], self::num($s['net_sales']), self::num($s['cogs']), self::num($s['gross_profit']), self::marginText($s['margin'])]);
        } elseif ($type === 'inventory') {
            $v = self::inventoryValue();
            fputcsv($out, ['Inventory Value', 'As of ' . $v['as_of']]);
            fputcsv($out, self::csvColumns('inventory'));
            foreach ($v['categories'] as $c) {
                fputcsv($out, [self::safe($c['category']), $c['pieces'], self::num($c['at_cost']), self::num($c['at_price'])]);
            }
            fputcsv($out, ['Total', $v['pieces'], self::num($v['at_cost']), self::num($v['at_price'])]);
            fputcsv($out, []);
            fputcsv($out, ['Value at cost', self::num($v['at_cost'])]);
            fputcsv($out, ['Value at selling price', self::num($v['at_price'])]);
            fputcsv($out, ["Difference (if everything sold at today's prices)", self::num($v['difference'])]);
            fputcsv($out, [self::inventoryCounts($v), '']);
        } else {
            $report = self::salesJournal($from, $to, $group);
            fputcsv($out, self::csvColumns('sales'));
            $byKey = array_column($report['groups'], null, 'key');
            $last  = count($report['rows']) - 1;
            foreach ($report['rows'] as $i => $r) {
                fputcsv($out, ['Receipt', self::safe($r['receipt_no']), self::csvOrCell($r), $r['date'], $r['time'], self::safe($r['cashier']),
                    self::num($r['gross']), self::num($r['discount']), self::num($r['net']), self::num($r['cash']), self::num($r['gcash'])]);
                if ($i === $last || $report['rows'][$i + 1]['group'] !== $r['group']) {
                    $d = $byKey[$r['group']];
                    fputcsv($out, [self::csvSubtotal($group), $d['count'] . ' receipts', '', self::csvBucket($d), '', '', self::num($d['gross']), self::num($d['discount']), self::num($d['net']), self::num($d['cash']), self::num($d['gcash'])]);
                }
            }
            $t = $report['total'];
            fputcsv($out, ['Period total', $t['count'] . ' receipts', '', $from . ' to ' . $to, '', '', self::num($t['gross']), self::num($t['discount']), self::num($t['net']), self::num($t['cash']), self::num($t['gcash'])]);
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * The Sales Journal CSV's "OR No" cell: the number, then " (duplicate)" for an OR number on more than one
     * receipt and " (voided duplicate of #XXXX)" for a voided receipt, so the columns stay the same.
     */
    private static function csvOrCell(array $r): string
    {
        return self::safe(($r['or_number'] ?? '—')
            . ($r['duplicate'] ? ' (duplicate)' : '')
            . ($r['voided'] !== null ? ' (' . lcfirst($r['voided']) . ')' : ''));
    }

    /**
     * The Period Summary as label / formatted value pairs, in the order it is read. "Less: sales with no
     * cost" only when there are any; the margin follows gross profit.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function summaryLines(array $s): array
    {
        $s += ['no_cost' => $s['no_cost_sales'] ?? 0.0];
        $lines = [];
        foreach (self::SUMMARY_LINES as $key => $label) {
            if ($key === 'no_cost' && ! self::hasNoCost($s)) {
                continue;
            }
            $lines[] = [$label, in_array($key, ['receipts', 'orders'], true) ? (string) $s[$key] : self::num($s[$key])];
            if ($key === 'gross_profit') {
                $lines[] = ['Margin', self::marginText($s['margin'])];
            }
        }

        return $lines;
    }
}
