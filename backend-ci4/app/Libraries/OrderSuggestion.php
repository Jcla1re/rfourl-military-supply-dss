<?php

namespace App\Libraries;

use App\Models\ClusterSegmentModel;
use App\Models\DssParameterModel;
use App\Models\PdssComputationModel;
use App\Models\ReorderAlertModel;
use App\Models\StockOrderModel;
use CodeIgniter\I18n\Time;

/**
 * Order suggestions for the next 3 months (B5): when to order each active size and how much. It uses the numbers the
 * rest of the system already shows, so the owner never sees two answers for the same size:
 *
 *   on hand        products.current_stock
 *   reorder point  products.manual_rop_warning: the value Reorder Alerts compares against (ProductModel::getStatus)
 *   order qty      what Reorder Alerts / the purchase order dialog suggest: the open alert's recommended_eoq, else
 *                  the DSS run's Order Qty (pdss_computation.eoq_value = max(EOQ, system min, supplier min))
 *   lead time      the main supplier's delivery time, 7 days when there is none (as dss:run uses)
 *   on order       sum of (shipped ?? ordered) quantity on open orders (Order Confirmed, Preparing, Shipped)
 *   demand         the projection (DemandProjection) of each month, spread evenly over its days; the DSS average
 *                  daily demand when a month has no projection
 *
 * The rules, in this order (forItem()):
 *   a) the size is on Reorder Alerts at Reorder Now and not ordered (the To order or Dismissed tab):
 *      "Order now", the order qty. The same sizes as Reorder Alerts, always.
 *   e) no DSS result for the size: "No suggestion yet — run the DSS"; a DSS result but no reorder point (no sales
 *      in its window): "No reorder point — no sales in the DSS window (last N days)"; a reorder point but no
 *      order qty: "No suggestion yet — run the DSS".
 *   b) on order, and on hand + on order is still at or below the reorder point: "Ordered — may not be enough".
 *   c) day by day from today to the window end: position = on hand + on order, minus each day's projected sales;
 *      the first day it reaches the reorder point is an order-by date (order qty), then the qty is added and the
 *      walk goes on (0, 1 or more orders in the window).
 *   d) no crossing: "No order needed".
 *
 * forItem() is pure (no database). build() reads everything with a fixed number of queries.
 */
class OrderSuggestion
{
    public const MONTHS = 3;

    /** "Add to the same order" and the amber badge: due within this many days. */
    public const SOON_DAYS = 14;

    public const ORDER_NOW     = 'order_now';
    public const ORDER_BY      = 'order_by';
    public const ORDERED_SHORT = 'ordered_short';
    public const NONE_NEEDED   = 'none_needed';
    public const NO_SUGGESTION = 'no_suggestion';
    public const NO_ROP        = 'no_rop';

    public const DISMISSED_LABEL = 'Order now · dismissed in Reorder Alerts';

    public const DEFAULT_LEAD_TIME = 7;

    /** Sort order: order now, then by date, then warnings, then nothing to do. */
    private const RANK = [self::ORDER_NOW => 0, self::ORDER_BY => 1, self::ORDERED_SHORT => 2, self::NONE_NEEDED => 3, self::NO_ROP => 4, self::NO_SUGGESTION => 5];

    public const FOOTNOTE = '"Order now" = the same items as Reorder Alerts › Reorder Now.';

    // ------------------------------------------------------------------ dates

    /** Today through the same day 3 months later (cut to the month's end: Nov 30 + 3 months = Feb 28). */
    public static function windowEnd(string $today): string
    {
        $first = (new \DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('+' . self::MONTHS . ' months');
        $day   = min((int) substr($today, 8, 2), (int) $first->format('t'));

        return $first->format('Y-m-') . sprintf('%02d', $day);
    }

    /** "Dec 11", or "Jan 4, 2027" when the year is not today's. */
    public static function dateText(string $date, string $today): string
    {
        $t = strtotime($date);

        return substr($date, 0, 4) === substr($today, 0, 4) ? date('M j', $t) : date('M j, Y', $t);
    }

    /** "No reorder point — no sales in the DSS window (last 730 days)". */
    public static function noRopLabel(?int $lookbackDays): string
    {
        return 'No reorder point — no sales in the DSS window' . ($lookbackDays !== null && $lookbackDays > 0 ? ' (last ' . number_format($lookbackDays) . ' days)' : '');
    }

    private static function days(int $n): string
    {
        return $n === 1 ? '1 day' : "{$n} days";
    }

    // ------------------------------------------------------------------ one size (pure)

    /**
     * @param array{on_hand: int, rop: int, qty: int|null, lead: int, board_tab: string|null, on_order: int,
     *              orders: list<array{label: string, expected: string|null}>, monthly: array<string, float|null>,
     *              avg_daily: float|null, has_dss?: bool, lookback?: int|null} $in  monthly: 'YYYY-MM' => projected units
     *              for every month of the window; has_dss: the size has a DSS result (default true); lookback: the DSS
     *              window in days (dss_parameters.demand_lookback_days)
     *
     * @return array{status: string, label: string, date: string|null, qty: int|null, suggested: list<array{date: string, qty: int}>,
     *               why: string, basis: string|null, late_since: string|null}
     */
    public static function forItem(array $in, string $today): array
    {
        $onHand  = (int) $in['on_hand'];
        $rop     = max(0, (int) $in['rop']);
        $qty     = $in['qty'] !== null ? (int) $in['qty'] : null;
        $lead    = (int) $in['lead'];
        $onOrder = (int) $in['on_order'];
        $end     = self::windowEnd($today);

        $late = null;
        foreach ($in['orders'] as $o) {
            if ($o['expected'] !== null && $o['expected'] < $today && ($late === null || $o['expected'] < $late)) {
                $late = $o['expected'];
            }
        }
        $stock = "{$onHand} on hand";
        if ($onOrder > 0 || $in['orders'] !== []) {
            $stock .= " + {$onOrder} on order (" . implode(', ', array_column($in['orders'], 'label'))
                . ($late !== null ? ', late since ' . self::dateText($late, $today) : '') . ')';
        }
        $result = static fn (string $status, string $label, ?string $date, ?int $q, array $orders, string $why, ?string $basis = null): array => [
            'status' => $status, 'label' => $label, 'date' => $date, 'qty' => $q, 'suggested' => $orders, 'why' => $why, 'basis' => $basis, 'late_since' => $late,
        ];

        // a) Reorder Alerts › Reorder Now, not ordered.
        if (in_array($in['board_tab'], ['order', 'dismissed'], true)) {
            $why   = "{$onHand} on hand is at or below the reorder point ({$rop}): order " . ($qty ?? 0) . ' now; delivery takes ' . self::days($lead) . '.';
            $label = $in['board_tab'] === 'dismissed' ? self::DISMISSED_LABEL : 'Order now';

            return $result(self::ORDER_NOW, $label, $today, $qty, [['date' => $today, 'qty' => (int) $qty]], $why);
        }

        // e) Nothing to work with yet: no DSS result, or one with no reorder point (no sales in its window).
        $runDss = static fn (string $why): array => $result(self::NO_SUGGESTION, 'No suggestion yet — run the DSS', null, null, [], $why);
        if (! ($in['has_dss'] ?? true)) {
            return $runDss('No DSS result for this item yet. Run the DSS (Settings › DSS Parameters).');
        }
        if ($rop <= 0) {
            $lookback = isset($in['lookback']) ? (int) $in['lookback'] : null;

            return $result(self::NO_ROP, self::noRopLabel($lookback), null, null, [], 'The latest DSS run found no sales of this item in its window'
                . ($lookback !== null && $lookback > 0 ? ' (last ' . number_format($lookback) . ' days)' : '') . ', so it has no reorder point.');
        }
        if ($qty === null || $qty <= 0) {
            return $runDss('No order quantity yet. Run the DSS (Settings › DSS Parameters).');
        }

        // b) Already ordered, and still not above the reorder point.
        if (($onOrder > 0 || $in['board_tab'] === 'ordered') && $onHand + $onOrder <= $rop) {
            return $result(self::ORDERED_SHORT, 'Ordered — may not be enough', null, null, [], "{$stock} is still at or below the reorder point ({$rop}); the order may not be enough.");
        }

        // c) Walk day by day.
        $basis = 'projection';
        $rates = [];
        for ($d = new \DateTimeImmutable($today); $d->format('Y-m-d') <= $end; $d = $d->modify('first day of next month')) {
            $ym   = $d->format('Y-m');
            $proj = $in['monthly'][$ym] ?? null;
            if ($proj === null) {
                if ($in['avg_daily'] === null) {
                    return $result(self::NO_SUGGESTION, 'No suggestion yet — run the DSS', null, null, [], 'No sales history to project from yet. Run the DSS (Settings › DSS Parameters).');
                }
                $basis      = 'average';
                $rates[$ym] = (float) $in['avg_daily'];
            } else {
                $rates[$ym] = (float) $proj / RealSales::daysIn($ym);
            }
        }

        $position = (float) ($onHand + $onOrder);
        $sold     = 0.0;
        $orders   = [];
        for ($d = new \DateTimeImmutable($today); ($date = $d->format('Y-m-d')) <= $end; $d = $d->modify('+1 day')) {
            $rate      = $rates[substr($date, 0, 7)];
            $position -= $rate;
            $sold     += $rate;
            if ($position <= $rop + 1e-9) {
                $orders[]  = ['date' => $date, 'qty' => $qty];
                $position += $qty;
            }
        }
        $note = $basis === 'average' ? ' Based on average daily demand (no monthly history yet).' : '';

        if ($orders === []) {
            $verb = $onOrder > 0 ? 'cover' : 'covers';

            return $result(self::NONE_NEEDED, 'No order needed', null, null, [], "{$stock} {$verb} the projected " . number_format((int) round($sold)) . ' sold through ' . self::dateText($end, $today) . '.' . $note, $basis);
        }

        $first = $orders[0]['date'];
        $why   = "{$stock} falls to {$rop} (reorder point) by " . self::dateText($first, $today) . '; delivery takes ' . self::days($lead) . '.';
        foreach (array_slice($orders, 1) as $o) {
            $why .= " Then order {$o['qty']} again by " . self::dateText($o['date'], $today) . '.';
        }

        return $result(self::ORDER_BY, 'Order by ' . self::dateText($first, $today), $first, $qty, $orders, $why . $note, $basis);
    }

    /** red (order now) / amber (within 14 days, or a warning) / green (later) / grey (nothing to order). */
    public static function badge(array $s, string $today): string
    {
        return match ($s['status']) {
            self::ORDER_NOW     => 'red',
            self::ORDERED_SHORT => 'amber',
            self::ORDER_BY      => (strtotime($s['date']) - strtotime($today)) / 86400 <= self::SOON_DAYS ? 'amber' : 'green',
            default             => 'grey',
        };
    }

    // ------------------------------------------------------------------ grouping (pure)

    /** Order now, then the earliest date, then warnings, then the rest; by name within each. */
    public static function sortRows(array $rows): array
    {
        usort($rows, static fn ($a, $b) => [self::RANK[$a['status']], $a['date'] ?? '9999', strtolower($a['name'])]
            <=> [self::RANK[$b['status']], $b['date'] ?? '9999', strtolower($b['name'])]);

        return $rows;
    }

    /**
     * One supplier's summary: its next order (the earliest date), the items due within 14 days after it, counts.
     *
     * @param list<array> $rows the supplier's rows
     */
    public static function supplierSummary(array $rows, string $today): array
    {
        $dated = array_values(array_filter($rows, static fn ($r) => in_array($r['status'], [self::ORDER_NOW, self::ORDER_BY], true)));
        $next  = $dated === [] ? null : min(array_column($dated, 'date'));
        $soon  = $next === null ? null : date('Y-m-d', strtotime($next . ' +' . self::SOON_DAYS . ' days'));

        $first = $next === null ? [] : array_values(array_filter($dated, static fn ($r) => $r['date'] === $next));
        $add   = $next === null ? [] : array_values(array_filter($dated, static fn ($r) => $r['date'] > $next && $r['date'] <= $soon));
        $now   = $next !== null && $next <= $today;

        $status = $now ? self::ORDER_NOW : ($next !== null ? self::ORDER_BY : self::NONE_NEEDED);

        return [
            'next'         => $next,
            'status'       => $status,
            'label'        => $now ? 'Order now' : ($next !== null ? 'Order by ' . self::dateText($next, $today) : 'No order needed'),
            'badge'        => self::badge(['status' => $status, 'date' => $next], $today),
            'first_items'  => $first,
            'add_items'    => $add,
            'needing'      => count($dated),
            // "Order now" column = Reorder Alerts' To order tab; dismissed sizes (also Order now) are counted apart.
            'now'          => count(array_filter($rows, static fn ($r) => $r['status'] === self::ORDER_NOW && ($r['board_tab'] ?? null) !== 'dismissed')),
            'dismissed'    => count(array_filter($rows, static fn ($r) => $r['status'] === self::ORDER_NOW && ($r['board_tab'] ?? null) === 'dismissed')),
            'later'        => count(array_filter($rows, static fn ($r) => $r['status'] === self::ORDER_BY)),
            'warnings'     => count(array_filter($rows, static fn ($r) => $r['status'] === self::ORDERED_SHORT)),
            'no_order'     => count(array_filter($rows, static fn ($r) => $r['status'] === self::NONE_NEEDED)),
            'no_suggestion'=> count(array_filter($rows, static fn ($r) => $r['status'] === self::NO_SUGGESTION)),
            'no_rop'       => count(array_filter($rows, static fn ($r) => $r['status'] === self::NO_ROP)),
            'items'        => count($rows),
        ];
    }

    // ------------------------------------------------------------------ the database

    /**
     * Every active size in the scope with its suggestion, plus the per-supplier summaries.
     *
     * @param array{type: string, id: string|null, label?: string} $scope all | item | supplier | none
     *
     * @return array{today: string, window_end: string, window_label: string, rows: list<array>, suppliers: list<array>, dss_run_at: string|null}
     */
    public static function build(array $scope, ?string $today = null): array
    {
        $today ??= RealSales::today();
        $end     = self::windowEnd($today);
        $db      = db_connect();

        // 1. the sizes
        $builder = $db->table('products')->where('is_active', 1);
        if ($scope['type'] === 'item') {
            $builder->where('item_id', (string) $scope['id']);
        } elseif ($scope['type'] === 'supplier') {
            $builder->where('supplier_id', (string) $scope['id']);
        }
        $products = $builder->get()->getResultArray();

        // 2. suppliers (all rows, archived and sample ones too)
        $suppliers = [];
        foreach ($db->table('suppliers')->get()->getResultArray() as $s) {
            $suppliers[(string) $s['supplier_id']] = $s;
        }
        if ($scope['type'] === 'none') {
            $products = array_values(array_filter($products, static fn ($p) => ! isset($suppliers[(string) ($p['supplier_id'] ?? '')])));
        }

        // 3. Reorder Alerts' own board (the same check and the same alert rows), 4. the latest DSS numbers
        $board = [];
        foreach ((new ReorderAlertModel())->reorderNowBoard() as $size) {
            $board[(string) $size['item_id']] = $size;
        }
        $latest = [];
        foreach ((new PdssComputationModel())->latestPerItem() as $c) {
            $latest[(string) $c['item_id']] = $c;
        }
        // 5. the computation an alert points to (Reorder Alerts shows that run's Order Qty)
        $alertComputationIds = array_values(array_unique(array_filter(array_map(static fn ($b) => $b['alert']['computation_id'] ?? null, $board))));
        $byId                = $alertComputationIds === [] ? [] : array_column((new PdssComputationModel())->whereIn('computation_id', $alertComputationIds)->findAll(), null, 'computation_id');

        // 6. open order lines
        $open = [];
        foreach ($db->table('so_item si')
            ->select('si.item_id, so.so_id, so.po_number, so.expected_delivery_date, SUM(COALESCE(si.shipped_quantity, si.order_quantity)) AS qty', false)
            ->join('stock_order so', 'so.so_id = si.so_id')
            ->whereIn('so.status', SupplierProcurement::IN_PROGRESS)
            ->groupBy('si.item_id, so.so_id, so.po_number, so.expected_delivery_date')
            ->orderBy('so.so_id', 'ASC')
            ->get()->getResultArray() as $r) {
            $open[(string) $r['item_id']][] = [
                'so_id'    => (string) $r['so_id'],
                'label'    => StockOrderModel::label($r),
                'expected' => ! empty($r['expected_delivery_date']) ? substr((string) $r['expected_delivery_date'], 0, 10) : null,
                'qty'      => (int) $r['qty'],
            ];
        }

        // 7. the real monthly sales per size (one grouped query) and the shop's months, 8. classes, 9. DSS settings
        $shop     = DemandProjection::shop();
        $units    = DemandProjection::unitsByItem($scope, $shop['real']);
        $complete = static fn (int $y, int $m): bool => DemandProjection::isCompleteMonth($y, $m, $shop['months'], $shop['first'], $shop['last'], $shop['real']);
        $classes  = (new ClusterSegmentModel())->classByItem();
        $dss      = (new DssParameterModel())->current();
        $minimum  = (int) ($dss['minimum_order_qty'] ?? 5);
        $lookback = isset($dss['demand_lookback_days']) ? (int) $dss['demand_lookback_days'] : null;

        $windowMonths = [];
        for ($d = new \DateTimeImmutable(substr($today, 0, 7) . '-01'); $d->format('Y-m-d') <= $end; $d = $d->modify('+1 month')) {
            $windowMonths[] = [(int) $d->format('Y'), (int) $d->format('n'), $d->format('Y-m')];
        }

        $rows = [];
        foreach ($products as $p) {
            $id       = (string) $p['item_id'];
            $size     = $board[$id] ?? null;
            $alert    = $size['alert'] ?? null;
            $computed = ! empty($alert['computation_id']) ? ($byId[$alert['computation_id']] ?? $latest[$id] ?? null) : ($latest[$id] ?? null);
            $orders   = $open[$id] ?? [];
            $supKey   = isset($suppliers[(string) ($p['supplier_id'] ?? '')]) ? (string) $p['supplier_id'] : SupplierTrend::NONE_KEY;
            $leadRaw  = $suppliers[$supKey]['lead_time_days'] ?? null;

            // Reorder Alerts: the alert's recommended qty, else the run's; a size at Reorder Now with neither gets
            // the system minimum, as the live sync gives its new alert (ReorderAlertModel::syncFromLiveInventory).
            $qty = $alert['recommended_eoq'] ?? ($computed['eoq_value'] ?? null);
            if ($qty === null && $size !== null) {
                $qty = $minimum;
            }

            $monthly = [];
            foreach ($windowMonths as [$y, $m, $ym]) {
                $monthly[$ym] = DemandProjection::month($units[$id] ?? [], $y, $m, $complete)['projection'];
            }

            $in = [
                'on_hand'   => (int) $p['current_stock'],
                'rop'       => max(0, (int) ($p['manual_rop_warning'] ?? 0)),
                'qty'       => $qty !== null ? (int) $qty : null,
                'lead'      => $leadRaw !== null ? (int) $leadRaw : self::DEFAULT_LEAD_TIME,
                'board_tab' => $size['tab'] ?? null,
                'on_order'  => array_sum(array_column($orders, 'qty')),
                'orders'    => $orders,
                'monthly'   => $monthly,
                'avg_daily' => isset($latest[$id]['avg_daily_demand']) ? (float) $latest[$id]['avg_daily_demand'] : null,
                'has_dss'   => isset($latest[$id]),
                'lookback'  => $lookback,
            ];
            $s = self::forItem($in, $today);

            $rows[] = $s + $in + [
                'item_id'       => $id,
                'code'          => ($p['product_code'] ?? '') !== '' ? (string) $p['product_code'] : $id,
                'item_name'     => (string) $p['item_name'],
                'size'          => trim((string) ($p['size'] ?? '')),
                'name'          => (string) $p['item_name'] . (trim((string) ($p['size'] ?? '')) !== '' ? ' (' . trim((string) $p['size']) . ')' : ''),
                'supplier'      => $supKey,
                'supplier_name' => $supKey === SupplierTrend::NONE_KEY ? SupplierTrend::NONE_NAME : (string) ($suppliers[$supKey]['company_name'] ?? $supKey),
                'order_qty'     => $in['qty'], // the Order Qty itself ('qty' is the suggestion's: null when nothing to order)
                'safety_stock'  => isset($latest[$id]['safety_stock']) ? (int) $latest[$id]['safety_stock'] : null,
                'class'         => $classes[$id] ?? null,
                'badge'         => self::badge($s, $today),
            ];
        }
        $rows = self::sortRows($rows);

        // Per supplier (the All items view): suppliers with active sizes in the scope.
        $bySupplier = [];
        foreach ($rows as $r) {
            $bySupplier[$r['supplier']][] = $r;
        }
        $summaries = [];
        foreach ($bySupplier as $key => $list) {
            $sup         = $suppliers[$key] ?? null;
            $summaries[] = self::supplierSummary($list, $today) + [
                'key'    => (string) $key,
                'name'   => $list[0]['supplier_name'],
                'sample' => (int) ($sup['is_sample'] ?? 0) === 1,
                'lead'   => $sup !== null && $sup['lead_time_days'] !== null ? (int) $sup['lead_time_days'] : self::DEFAULT_LEAD_TIME,
            ];
        }
        usort($summaries, static fn ($a, $b) => [self::RANK[$a['status']], $a['next'] ?? '9999', strtolower($a['name'])] <=> [self::RANK[$b['status']], $b['next'] ?? '9999', strtolower($b['name'])]);

        $dssRunAt = $db->table('pdss_computation')->selectMax('computed_at', 'mx')->get()->getRowArray()['mx'] ?? null;

        return [
            'today'        => $today,
            'window_end'   => $end,
            'window_label' => date('M j, Y', strtotime($today)) . ' – ' . date('M j, Y', strtotime($end)),
            'rows'         => $rows,
            'suppliers'    => $summaries,
            'dss_run_at'   => $dssRunAt,
            'lookback'     => $lookback,
        ];
    }

    // ------------------------------------------------------------------ CSV

    public const CSV_HEADER = ['item code', 'item name', 'size', 'supplier', 'status', 'order_by', 'qty', 'on_hand', 'on_order', 'open_orders', 'reorder_point', 'why'];

    /** One row per size: the suggestion. Text cells go through SupplierTrend::safe() (no formula injection). */
    public static function csv(array $o): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, self::CSV_HEADER);
        foreach ($o['rows'] as $r) {
            fputcsv($out, [
                SupplierTrend::safe($r['code']),
                SupplierTrend::safe($r['item_name']),
                SupplierTrend::safe($r['size']),
                SupplierTrend::safe($r['supplier_name']),
                SupplierTrend::safe($r['label']),
                $r['status'] === self::ORDER_NOW || $r['status'] === self::ORDER_BY ? (string) $r['date'] : '',
                $r['qty'] !== null && in_array($r['status'], [self::ORDER_NOW, self::ORDER_BY], true) ? (string) $r['qty'] : '',
                (string) $r['on_hand'],
                (string) $r['on_order'],
                SupplierTrend::safe(implode(' ', array_column($r['orders'], 'label'))),
                (string) $r['rop'],
                SupplierTrend::safe($r['why']),
            ]);
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
