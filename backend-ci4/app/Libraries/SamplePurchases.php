<?php

namespace App\Libraries;

use App\Models\SalesTransactionModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;

/**
 * SAMPLE purchase history, prepared by the researchers (the owner's real purchase records are confidential and
 * the panel asked for 5+ years of purchases). The logic behind `php spark sample-purchases load|remove`.
 *
 * It is reconstructed from the OFFICIAL sales (not voided, on or before the end date; never test sales), so
 * stock never goes below zero before a real sale. Per item / size (products.item_id), walking day by day:
 *
 *   opening lot   the size's non-bulk units sold in the 365 days from its first non-bulk sale (at least 1, at
 *                 most the order qty), arriving OPENING_DAYS_BEFORE days before that sale. Sizes with no
 *                 sales get nothing; sizes sold only in bulk get only their bulk purchases.
 *   restock       the owner's rule (below): order the order qty when on hand + on order falls to
 *                 OWNER_REORDER_AT or less after a day's sales, unless the size has no sale in the next
 *                 NO_SALE_HORIZON_DAYS days. Arrives after the supplier's delivery time; LATE_SHARE of the
 *                 supplier's order days take LATE_MIN_DAYS..LATE_MAX_DAYS instead. Never arrives after the end.
 *   safety net    a sale that would still take stock below zero gets an extra purchase arriving
 *                 SAFETY_DAYS_BEFORE days before it: the shortfall rounded UP to a multiple of the order qty.
 *   bulk          a bulk sale (sales_item.is_bulk) was ordered for the customer: exactly its qty, arriving
 *                 BULK_DAYS_BEFORE days before the sale; it never touches the shelf stock.
 *
 * Supplier = the item's CURRENT main supplier (never a sample supplier); price = the item's current unit cost
 * (flat over the years: a stated limitation). Sizes with no unit cost (NULL or 0) get NO sample purchases and
 * are listed by the command, so ₱0 purchases never appear silently. One receipt per supplier + order date +
 * arrival date; payment Cash or Check, chosen per receipt. Every random choice is a hash of (SEED, VERSION,
 * what is being decided), so the same sales give identical rows every time.
 *
 * Stored in sample_purchase_receipts / sample_purchase_lines (never stock_order / so_item), with the end date
 * and a fingerprint of the sales used. Only Sales & Demand Trends > Suppliers reads them, and only while the
 * fingerprint still matches (status()): sales added AFTER the end date never make the sample out of date.
 *
 * Version 2: the SAMPLE sales (App\Libraries\SampleSales, the official end + 1 to the sample end date, Nov 30, 2026
 * by default) are generated in the same load and continue the walk: the stock state on the official end date is
 * carried on, and restocks may arrive up to the sample end date. A decision dated on or before the official end only
 * looks ahead at official sales, and a purchase driven by a sample sale is never dated on or before it (afterEnd()),
 * so the history up to the official end is EXACTLY version 1's. load() and remove() always do both, in ONE
 * transaction, so sample sales and sample purchases can never get out of step.
 */
final class SamplePurchases
{
    /** 2: continues past the official end, driven by the sample sales (App\Libraries\SampleSales). */
    public const VERSION = 2;
    public const SEED    = 2026;
    /**
     * The version in every random choice's hash. Kept at 1 on purpose: version 2 must give EXACTLY version 1's history
     * up to the official end (same late deliveries, same Cash / Check), so only VERSION (stored on the rows) moves.
     */
    public const RANDOM_VERSION = 1;

    public const RECEIPTS = 'sample_purchase_receipts';
    public const LINES    = 'sample_purchase_lines';

    // ---------------------------------------------------------------- the owner's ordering rule (ONE place)
    // TODO(after feature/dss-validation merges): align these with Developer A's PolicySimulation (the DSS
    // validation backtest's owner rule) so both use one definition. Same rule today: order the owner's usual
    // order qty (dss_parameters.owner_usual_order_qty, 20; the item's supplier minimum when higher) when stock
    // on hand + on order is OWNER_REORDER_AT or less.

    /** Reorder when on hand + on order is this or less. */
    public const OWNER_REORDER_AT = 2;

    // ---------------------------------------------------------------- the reconstruction's own assumptions

    public const OPENING_DAYS_BEFORE   = 7;
    public const SAFETY_DAYS_BEFORE    = 3;
    public const BULK_DAYS_BEFORE      = 3;
    public const NO_SALE_HORIZON_DAYS  = 365;
    public const OPENING_WINDOW_DAYS   = 365;
    public const LATE_SHARE            = 0.20;
    public const LATE_MIN_DAYS         = 14;
    public const LATE_MAX_DAYS         = 28;
    public const CASH_SHARE            = 0.50;

    public const KINDS = ['opening', 'restock', 'safety', 'bulk'];

    public const LEGEND = 'Sample purchase history (prepared by the researchers)';

    /** The legend entry of the sample sales (hatched bars on the sales chart). */
    public const SALES_LEGEND = 'Sample sales (prepared by the researchers)';

    /** The note under the charts (page and PDF): note(). */
    public const NOTE = 'Sample data, prepared by the researchers. Official sales end %s; sample sales and purchases continue it to %s. %s';

    /** Tests only: the environment the production guard sees (null = the real ENVIRONMENT). */
    public static ?string $environmentForTests = null;

    public const LIVE_FLAG = 'i-know-this-is-live';

    // ---------------------------------------------------------------- guard

    /** load / remove on a production server are refused unless --i-know-this-is-live is given. Null = go on. */
    public static function productionRefusal(string $environment, string $action, bool $liveFlag, string $database): ?string
    {
        if ($environment !== 'production' || $liveFlag) {
            return null;
        }
        $what = $action === 'remove' ? 'delete the sample sales and sample purchase history' : 'replace the sample sales and sample purchase history';

        return 'Refused: CI_ENVIRONMENT is production. "' . $action . '" would ' . $what . ' in "' . $database . '" '
            . '(sample tables only; real purchases, stock and sales are never touched). Nothing was changed. If you mean '
            . 'it, run it again with --' . self::LIVE_FLAG . '.';
    }

    // ---------------------------------------------------------------- small helpers

    private static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400);
    }

    /** A number in [0, 1) from the seed, the version and what is being decided. */
    public static function random(int $seed, string $key): float
    {
        return hexdec(substr(hash('sha256', $seed . '|' . self::RANDOM_VERSION . '|' . $key), 0, 8)) / 4294967296;
    }

    /** Days from order to arrival for a supplier's restock orders placed on $orderDate (the same for the whole receipt). */
    public static function restockLead(int $seed, string $supplierId, string $orderDate, int $normal): int
    {
        if (self::random($seed, "late|{$supplierId}|{$orderDate}") < self::LATE_SHARE) {
            return self::LATE_MIN_DAYS + (int) floor(self::random($seed, "days|{$supplierId}|{$orderDate}") * (self::LATE_MAX_DAYS - self::LATE_MIN_DAYS + 1));
        }

        return $normal;
    }

    /**
     * A purchase driven by a SAMPLE sale (after $end) is never dated on or before $end: ordered on $end + 1 at the
     * earliest, and never arriving before it is ordered. So a safety purchase for one of the first sample sales can
     * come quicker than the supplier's delivery time (the owner's choice: stock never below zero, and the history up
     * to $end exactly as without sample sales).
     *
     * @return array{0: string, 1: string} [order date, arrival date]
     */
    public static function afterEnd(string $order, string $arrive, string $end): array
    {
        $first  = self::addDays($end, 1);
        $order  = max($order, $first);
        $arrive = max($arrive, $order);

        return [$order, $arrive];
    }

    private static function validDate(?string $d): bool
    {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    public static function tablesExist(?BaseConnection $db = null): bool
    {
        $db ??= db_connect();

        return $db->tableExists(self::RECEIPTS) && $db->tableExists(self::LINES) && $db->fieldExists('sample_to', self::RECEIPTS)
            && SampleSales::tablesExist($db);
    }

    // ---------------------------------------------------------------- the sales used

    /** The official sales used: not voided, on or before $end. The query builder for sales_item si + sales_transaction st. */
    private static function officialSalesQuery(BaseConnection $db, string $end)
    {
        return $db->table('sales_item si')
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->where('st.sale_date <', self::addDays($end, 1) . ' 00:00:00');
    }

    /**
     * A fingerprint of ONLY the sales the sample was built from (official sales up to $end). A sale added,
     * voided or changed on or before $end changes it; anything after $end does not.
     */
    public static function fingerprint(string $end, ?BaseConnection $db = null): string
    {
        $db ??= db_connect();
        $r = self::officialSalesQuery($db, $end)
            ->select('COUNT(*) AS n, SUM(si.quantity_sold) AS q, SUM(si.sales_item_id) AS ids, SUM(si.sales_item_id * si.quantity_sold) AS w, SUM(si.is_bulk) AS b, MIN(st.sale_date) AS a, MAX(st.sale_date) AS z', false)
            ->get()->getRowArray() ?? [];

        return hash('sha256', implode('|', [
            $end, (int) ($r['n'] ?? 0), (int) ($r['q'] ?? 0), (int) ($r['ids'] ?? 0), (int) ($r['w'] ?? 0), (int) ($r['b'] ?? 0),
            substr((string) ($r['a'] ?? ''), 0, 19), substr((string) ($r['z'] ?? ''), 0, 19),
        ]));
    }

    // ---------------------------------------------------------------- the plan (pure: no database)

    /**
     * Builds the sample receipts from the sales. Pure and deterministic.
     *
     * @param list<array{date: string, item_id: string, qty: int, bulk: bool}>                                       $sales     official sales lines, in sale order
     * @param array<string, array{supplier_id: ?string, supplier_min_qty: ?int, unit_cost: ?float}>                 $products  by item_id
     * @param array<string, array{lead_time_days: int, is_sample: bool}>                                            $suppliers by supplier_id
     *
     * @return array{receipts: list<array>, skipped: array<string, array{sizes: int, units: int, items: list<string>}>, end: string}
     */
    public static function plan(array $sales, array $products, array $suppliers, int $ownerQty, string $end, int $seed = self::SEED, ?string $to = null): array
    {
        $to ??= $end;
        $skipped = ['unknown_item' => [], 'no_supplier' => [], 'sample_supplier' => [], 'no_cost' => []];
        $bySize  = [];
        foreach ($sales as $s) {
            $isSample = ! empty($s['sample']);
            if ((! $isSample && $s['date'] > $end) || ($isSample && ($s['date'] <= $end || $s['date'] > $to)) || $s['qty'] <= 0) {
                continue;
            }
            $id = (string) $s['item_id'];
            $p  = $products[$id] ?? null;
            $sid = $p['supplier_id'] ?? null;
            $reason = match (true) {
                $p === null                                             => 'unknown_item',
                $sid === null || $sid === '' || ! isset($suppliers[$sid]) => 'no_supplier',
                $suppliers[$sid]['is_sample']                           => 'sample_supplier',
                ($p['unit_cost'] ?? null) === null || (float) $p['unit_cost'] <= 0 => 'no_cost',
                default                                                 => null,
            };
            if ($reason !== null) {
                $skipped[$reason][$id] = ($skipped[$reason][$id] ?? 0) + (int) $s['qty'];

                continue;
            }
            $bySize[$id][] = $s;
        }
        ksort($bySize, SORT_STRING);

        $lines = [];
        foreach ($bySize as $id => $list) {
            $p    = $products[$id];
            $sid  = (string) $p['supplier_id'];
            $lead = max(0, (int) $suppliers[$sid]['lead_time_days']);
            $q    = max($ownerQty, (int) ($p['supplier_min_qty'] ?? 0));
            $cost = number_format((float) $p['unit_cost'], 2, '.', '');
            $add  = static function (string $kind, string $order, string $arrive, int $qty) use (&$lines, $id, $sid, $cost): void {
                $lines[] = ['item_id' => $id, 'supplier_id' => $sid, 'kind' => $kind, 'order_date' => $order, 'arrival_date' => $arrive, 'quantity' => $qty, 'unit_price' => $cost];
            };

            $days = [];
            foreach ($list as $s) {
                $days[$s['date']][] = $s;
            }
            ksort($days, SORT_STRING);
            $shelfDays = array_values(array_filter(array_keys($days), static fn ($d) => in_array(false, array_column($days[$d], 'bulk'), true)));
            // A decision dated on or before the official end ($end) only looks ahead at OFFICIAL sales (all of them are
            // on or before $end); sample sales (after $end) only drive decisions after it. So the history up to $end is
            // exactly what it is without sample sales.
            $officialShelf = array_values(array_filter($shelfDays, static fn ($d) => $d <= $end));

            $onHand  = 0;
            $pending = []; // list of [arrival, qty]
            if ($shelfDays !== []) {
                $first   = $shelfDays[0];
                $horizon = self::addDays($first, self::OPENING_WINDOW_DAYS);
                $firstYear = 0;
                foreach ($list as $s) {
                    if (! $s['bulk'] && $s['date'] < $horizon && ($first > $end || empty($s['sample']))) {
                        $firstYear += (int) $s['qty'];
                    }
                }
                $opening = max(1, min($q, $firstYear));
                $arrive  = self::addDays($first, -self::OPENING_DAYS_BEFORE);
                $order   = self::addDays($arrive, -$lead);
                if ($first > $end) {
                    // A size first sold in the sample period: nothing is decided before the official end for it.
                    [$order, $arrive] = self::afterEnd($order, $arrive, $end);
                }
                $add('opening', $order, $arrive, $opening);
                $pending[] = [$arrive, $opening];
            }

            $next = 0;    // index into $shelfDays of the first shelf-sale day after the current day
            $nextOff = 0; // the same, into $officialShelf
            foreach ($days as $day => $daySales) {
                foreach ($pending as $k => [$a, $qty]) {
                    if ($a <= $day) {
                        $onHand += $qty;
                        unset($pending[$k]);
                    }
                }
                foreach ($daySales as $s) {
                    $qty = (int) $s['qty'];
                    if ($s['bulk']) {
                        $arrive = self::addDays($day, -self::BULK_DAYS_BEFORE);
                        $add('bulk', self::addDays($arrive, -$lead), $arrive, $qty);

                        continue;
                    }
                    if ($onHand < $qty) {
                        $extra  = (int) ceil(($qty - $onHand) / $q) * $q;
                        $arrive = self::addDays($day, -self::SAFETY_DAYS_BEFORE);
                        $order  = self::addDays($arrive, -$lead);
                        if ($day > $end) {
                            [$order, $arrive] = self::afterEnd($order, $arrive, $end);
                        }
                        $add('safety', $order, $arrive, $extra);
                        $onHand += $extra;
                    }
                    $onHand -= $qty;
                }
                while ($next < count($shelfDays) && $shelfDays[$next] <= $day) {
                    $next++;
                }
                while ($nextOff < count($officialShelf) && $officialShelf[$nextOff] <= $day) {
                    $nextOff++;
                }
                $onOrder = array_sum(array_column($pending, 1));
                [$ahead, $at] = $day <= $end ? [$officialShelf, $nextOff] : [$shelfDays, $next];
                $saleAhead = $at < count($ahead) && $ahead[$at] <= self::addDays($day, self::NO_SALE_HORIZON_DAYS);
                if ($saleAhead && $onHand + $onOrder <= self::OWNER_REORDER_AT) {
                    $arrive = self::addDays($day, self::restockLead($seed, $sid, $day, $lead));
                    if ($arrive <= ($day <= $end ? $end : $to)) {
                        $add('restock', $day, $arrive, $q);
                        $pending[] = [$arrive, $q];
                    }
                }
            }
        }

        // Receipts: one per supplier + order date + arrival date. Same item and kind on one receipt: one line.
        $groups = [];
        foreach ($lines as $l) {
            $key = $l['supplier_id'] . '|' . $l['order_date'] . '|' . $l['arrival_date'];
            $groups[$key] ??= ['supplier_id' => $l['supplier_id'], 'order_date' => $l['order_date'], 'arrival_date' => $l['arrival_date'], 'lines' => []];
            $lk = $l['item_id'] . '|' . $l['kind'];
            if (isset($groups[$key]['lines'][$lk])) {
                $groups[$key]['lines'][$lk]['quantity'] += $l['quantity'];
            } else {
                $groups[$key]['lines'][$lk] = ['item_id' => $l['item_id'], 'kind' => $l['kind'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price']];
            }
        }
        usort($groups, static fn ($a, $b) => [$a['arrival_date'], $a['supplier_id'], $a['order_date']] <=> [$b['arrival_date'], $b['supplier_id'], $b['order_date']]);

        $receipts = [];
        foreach ($groups as $n => $g) {
            ksort($g['lines'], SORT_STRING);
            $normal     = max(0, (int) $suppliers[$g['supplier_id']]['lead_time_days']);
            $receipts[] = [
                'receipt_no'     => sprintf('SPR-%05d', $n + 1),
                'supplier_id'    => $g['supplier_id'],
                'order_date'     => $g['order_date'],
                'arrival_date'   => $g['arrival_date'],
                'is_late'        => self::daysBetween($g['order_date'], $g['arrival_date']) > $normal ? 1 : 0,
                'payment_method' => self::random($seed, "pay|{$g['supplier_id']}|{$g['order_date']}|{$g['arrival_date']}") < self::CASH_SHARE ? 'Cash' : 'Check',
                'lines'          => array_values($g['lines']),
            ];
        }

        $out = [];
        foreach ($skipped as $reason => $items) {
            ksort($items, SORT_STRING);
            $out[$reason] = ['sizes' => count($items), 'units' => array_sum($items), 'items' => array_map('strval', array_keys($items))];
        }

        return ['receipts' => $receipts, 'skipped' => $out, 'end' => $end, 'to' => $to];
    }

    // ---------------------------------------------------------------- load / remove

    /**
     * The dates of a load. The official end is ALWAYS the "Official history ends" setting: the sample sales start the
     * day after it, so no other end could be right. The sample end date is --sample-to, else SampleSales::DEFAULT_TO.
     * Refused when the setting is empty, or when the sample end is not a date, is on or before the official end, is in
     * the future, or is on or after "Real use starts" (sample sales never overlap real ones).
     *
     * @return array{end: ?string, to: ?string, error: ?string}
     */
    public static function endDate(?string $setting, ?string $realStart, ?string $sampleTo, string $today): array
    {
        $none = static fn (string $error): array => ['end' => null, 'to' => null, 'error' => $error];
        if ($setting === null) {
            return $none("No end date: 'Official history ends' (Settings › DSS Parameters) is empty. Set it (the last day of the official sales), then load again.");
        }
        $to = $sampleTo !== null && $sampleTo !== '' ? $sampleTo : SampleSales::DEFAULT_TO;
        if (! self::validDate($to)) {
            return $none('--sample-to must be a date (YYYY-MM-DD).');
        }
        if ($to <= $setting) {
            return $none("The sample end date ({$to}) must be after 'Official history ends' ({$setting}).");
        }
        if ($to > $today) {
            return $none("The sample end date ({$to}) can't be in the future.");
        }
        if ($realStart !== null && $to >= $realStart) {
            return $none("The sample end date ({$to}) must be before 'Real use starts' ({$realStart}): sample sales never overlap real ones.");
        }

        return ['end' => $setting, 'to' => $to, 'error' => null];
    }

    /**
     * Replaces the sample rows (and ONLY them): the sample sales and the sample purchase history, together, in ONE
     * transaction.
     *
     * @return array{ok: bool, errors: list<string>, end: ?string, to: ?string, receipts: int, lines: int, by_kind: array, skipped: array, fingerprint: ?string, sales: array}
     */
    public static function load(?string $sampleTo = null, ?BaseConnection $db = null, ?string $today = null): array
    {
        $db ??= db_connect();
        $out = ['ok' => false, 'errors' => [], 'end' => null, 'to' => null, 'receipts' => 0, 'lines' => 0, 'by_kind' => [], 'by_kind_after' => [], 'skipped' => [], 'fingerprint' => null, 'sales' => []];

        if (! self::tablesExist($db)) {
            $out['errors'][] = 'The database is not ready (the sample tables are missing or out of date). Run: php spark migrate';

            return $out;
        }
        $today ??= Time::now(config('App')->appTimezone)->toDateString();
        $real = RealSales::settings();
        $e    = self::endDate($real['end'], $real['start'], $sampleTo, $today);
        if ($e['error'] !== null) {
            $out['errors'][] = $e['error'];

            return $out;
        }
        [$end, $to] = [$e['end'], $e['to']];

        $sales = [];
        foreach (self::officialSalesQuery($db, $end)
            ->select('st.sale_date, si.item_id, si.quantity_sold, si.is_bulk')
            ->orderBy('st.sale_date', 'ASC')->orderBy('st.sales_id', 'ASC')->orderBy('si.sales_item_id', 'ASC')
            ->get()->getResultArray() as $r) {
            $sales[] = ['date' => substr((string) $r['sale_date'], 0, 10), 'item_id' => (string) $r['item_id'], 'qty' => (int) $r['quantity_sold'], 'bulk' => (int) $r['is_bulk'] === 1];
        }
        if ($sales === []) {
            $out['errors'][] = "There are no official sales on or before {$end}, so there is nothing to reconstruct. Nothing was changed.";

            return $out;
        }

        $products  = [];
        $forSales  = [];
        foreach ($db->table('products')->select('item_id, supplier_id, supplier_min_qty, unit_cost, selling_price, is_active')->get()->getResultArray() as $p) {
            $id = (string) $p['item_id'];
            $products[$id] = ['supplier_id' => $p['supplier_id'] !== null ? (string) $p['supplier_id'] : null, 'supplier_min_qty' => $p['supplier_min_qty'] !== null ? (int) $p['supplier_min_qty'] : null, 'unit_cost' => $p['unit_cost'] !== null ? (float) $p['unit_cost'] : null];
            $forSales[$id] = ['supplier_id' => $products[$id]['supplier_id'], 'selling_price' => $p['selling_price'] !== null ? (float) $p['selling_price'] : null, 'is_active' => (int) ($p['is_active'] ?? 1) === 1];
        }
        $suppliers = [];
        foreach ($db->table('suppliers')->select('supplier_id, lead_time_days, is_sample')->get()->getResultArray() as $s) {
            $suppliers[(string) $s['supplier_id']] = ['lead_time_days' => (int) $s['lead_time_days'], 'is_sample' => (int) ($s['is_sample'] ?? 0) === 1];
        }
        $ownerQty = ProcurementComparison::ownerQty($db->table('dss_parameters')->orderBy('id', 'ASC')->get()->getRowArray() ?? []);

        // The sample sales first; then the purchases, walked over the official sales and the sample sales.
        $ss   = SampleSales::plan($sales, $forSales, $suppliers, $end, $to, SampleSales::SEED);
        $plan = self::plan(array_merge($sales, SampleSales::asSalesLines($ss)), $products, $suppliers, $ownerQty, $end, self::SEED, $to);
        $fp   = self::fingerprint($end, $db);
        $now  = Time::now()->toDateTimeString();

        $receiptRows = [];
        $lineRows    = [];
        foreach ($plan['receipts'] as $i => $r) {
            $receiptRows[] = [
                'receipt_id' => $i + 1, 'receipt_no' => $r['receipt_no'], 'supplier_id' => $r['supplier_id'], 'order_date' => $r['order_date'], 'arrival_date' => $r['arrival_date'],
                'is_late' => $r['is_late'], 'payment_method' => $r['payment_method'], 'generator_version' => self::VERSION, 'seed' => self::SEED,
                'source_end' => $end, 'sample_to' => $to, 'source_fingerprint' => $fp, 'created_at' => $now,
            ];
            $kinds = $r['arrival_date'] <= $end ? 'by_kind' : 'by_kind_after';
            foreach ($r['lines'] as $l) {
                $lineRows[] = ['line_id' => count($lineRows) + 1, 'receipt_id' => $i + 1, 'item_id' => $l['item_id'], 'kind' => $l['kind'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'generator_version' => self::VERSION, 'seed' => self::SEED];
                // by_kind: the whole history; by_kind_after: only what arrives after the official end.
                $out['by_kind'][$l['kind']] ??= ['lines' => 0, 'units' => 0, 'cents' => 0];
                $out['by_kind'][$l['kind']]['lines']++;
                $out['by_kind'][$l['kind']]['units'] += $l['quantity'];
                $out['by_kind'][$l['kind']]['cents'] += (int) round($l['quantity'] * (float) $l['unit_price'] * 100);
                if ($kinds === 'by_kind_after') {
                    $out['by_kind_after'][$l['kind']] ??= ['lines' => 0, 'units' => 0, 'cents' => 0];
                    $out['by_kind_after'][$l['kind']]['lines']++;
                    $out['by_kind_after'][$l['kind']]['units'] += $l['quantity'];
                    $out['by_kind_after'][$l['kind']]['cents'] += (int) round($l['quantity'] * (float) $l['unit_price'] * 100);
                }
            }
        }

        $saleRows = [];
        $saleLineRows = [];
        $sum = ['receipts' => 0, 'lines' => 0, 'units' => 0, 'cents' => 0, 'by_month' => []];
        foreach ($ss['sales'] as $i => $s) {
            $cents = 0;
            foreach ($s['lines'] as $l) {
                $saleLineRows[] = ['line_id' => count($saleLineRows) + 1, 'sale_id' => $i + 1, 'item_id' => $l['item_id'], 'supplier_id' => $l['supplier_id'], 'quantity' => $l['quantity'],
                    'selling_price' => $l['selling_price'], 'generator_version' => SampleSales::VERSION, 'seed' => SampleSales::SEED];
                $c      = (int) round($l['quantity'] * (float) $l['selling_price'] * 100);
                $cents += $c;
                $ym     = substr($s['date'], 0, 7);
                $sum['by_month'][$ym] ??= ['days' => 0, 'units' => 0, 'cents' => 0];
                $sum['by_month'][$ym]['units'] += $l['quantity'];
                $sum['by_month'][$ym]['cents'] += $c;
                $sum['units'] += $l['quantity'];
                $sum['lines']++;
            }
            $sum['by_month'][substr($s['date'], 0, 7)]['days']++;
            $sum['cents'] += $cents;
            $saleRows[] = [
                'sale_id' => $i + 1, 'receipt_no' => $s['receipt_no'], 'sale_date' => $s['date'] . ' ' . SampleSales::SALE_TIME, 'total_amount' => number_format($cents / 100, 2, '.', ''),
                'generator_version' => SampleSales::VERSION, 'seed' => SampleSales::SEED, 'source_end' => $end, 'sample_to' => $to, 'source_fingerprint' => $fp, 'created_at' => $now,
            ];
        }
        $sum['receipts'] = count($saleRows);

        $db->transStart();
        foreach ([SampleSales::LINES, SampleSales::SALES, self::LINES, self::RECEIPTS] as $table) {
            $db->table($table)->emptyTable();
        }
        foreach ([self::RECEIPTS => $receiptRows, self::LINES => $lineRows, SampleSales::SALES => $saleRows, SampleSales::LINES => $saleLineRows] as $table => $rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $db->table($table)->insertBatch($chunk);
            }
        }
        $db->transComplete();

        if ($db->transStatus() === false) {
            $out['errors'][] = 'Something went wrong while saving, so nothing was changed.';

            return $out;
        }

        return ['ok' => true, 'end' => $end, 'to' => $to, 'receipts' => count($receiptRows), 'lines' => count($lineRows), 'skipped' => $plan['skipped'], 'fingerprint' => $fp,
            'sales' => $sum + ['sizes' => $ss['sizes'], 'skipped' => $ss['skipped'], 'index' => $ss['index']]] + $out;
    }

    /**
     * Deletes every sample row (sample sales and sample purchases, together, in one transaction), and nothing else.
     *
     * @return array{ok: bool, errors: list<string>, receipts: int, lines: int, sales: int, sale_lines: int}
     */
    public static function remove(?BaseConnection $db = null): array
    {
        $db ??= db_connect();
        $out = ['ok' => false, 'errors' => [], 'receipts' => 0, 'lines' => 0, 'sales' => 0, 'sale_lines' => 0];
        if (! self::tablesExist($db)) {
            $out['errors'][] = 'The database is not ready (the sample tables are missing or out of date). Run: php spark migrate';

            return $out;
        }
        $out['lines']      = $db->table(self::LINES)->countAllResults();
        $out['receipts']   = $db->table(self::RECEIPTS)->countAllResults();
        $out['sale_lines'] = $db->table(SampleSales::LINES)->countAllResults();
        $out['sales']      = $db->table(SampleSales::SALES)->countAllResults();

        $db->transStart();
        foreach ([SampleSales::LINES, SampleSales::SALES, self::LINES, self::RECEIPTS] as $table) {
            $db->table($table)->emptyTable();
        }
        $db->transComplete();
        $out['ok'] = $db->transStatus() !== false;
        if (! $out['ok']) {
            $out['errors'][] = 'Something went wrong, so nothing was removed.';
        }

        return $out;
    }

    // ---------------------------------------------------------------- reading (Sales & Demand Trends > Suppliers only)

    /**
     * Is a sample loaded, and does it still match the sales it was built from? Fresh only when the sample sales and the
     * sample purchases come from the same load (same official end, sample end and fingerprint) and the fingerprint
     * still matches. A load made before the sample sales existed (no sample end) is not fresh: it needs loading again.
     *
     * @return array{loaded: bool, fresh: bool, end: ?string, to: ?string, version: ?int, seed: ?int}
     */
    public static function status(?BaseConnection $db = null): array
    {
        $db ??= db_connect();
        $none = ['loaded' => false, 'fresh' => false, 'end' => null, 'to' => null, 'version' => null, 'seed' => null];
        if (! self::tablesExist($db)) {
            return $none;
        }
        $rows = $db->table(self::RECEIPTS)->select('source_end, sample_to, source_fingerprint, generator_version, seed')->distinct()->get()->getResultArray();
        if ($rows === []) {
            return $none;
        }
        $r   = $rows[0];
        $end = substr((string) $r['source_end'], 0, 10);
        $to  = ($r['sample_to'] ?? null) !== null ? substr((string) $r['sample_to'], 0, 10) : null;

        // One load writes one end / sample end / fingerprint, on both kinds of rows; anything else is not a clean load.
        $sales = $db->table(SampleSales::SALES)->select('source_end, sample_to, source_fingerprint')->distinct()->get()->getResultArray();
        $same  = count($sales) === 1 && substr((string) $sales[0]['source_end'], 0, 10) === $end && $to !== null
            && substr((string) $sales[0]['sample_to'], 0, 10) === $to && (string) $sales[0]['source_fingerprint'] === (string) $r['source_fingerprint'];

        return [
            'loaded'  => true,
            'fresh'   => count($rows) === 1 && $same && hash_equals((string) $r['source_fingerprint'], self::fingerprint($end, $db)),
            'end'     => $end,
            'to'      => $to,
            'version' => (int) $r['generator_version'],
            'seed'    => (int) $r['seed'],
        ];
    }

    /** "Jul 29, 2026". */
    public static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('M j, Y');
    }

    /** "Jul 30–Nov 30, 2026" (the year once when both dates are in it). */
    public static function span(string $from, string $to): string
    {
        $f = new \DateTimeImmutable($from);
        $t = new \DateTimeImmutable($to);

        return $f->format('Y') === $t->format('Y') ? $f->format('M j') . '–' . $t->format('M j, Y') : $f->format('M j, Y') . '–' . $t->format('M j, Y');
    }

    /** The note under the charts: what is sample, where the official sales end, whether real use has started. */
    public static function note(array $status, ?string $realStart): string
    {
        return sprintf(self::NOTE, self::day((string) $status['end']), self::day((string) $status['to']),
            $realStart !== null ? 'Real use starts ' . self::day($realStart) . '.' : 'Real use has not started.');
    }

    /**
     * The stock check under the purchases chart, ALWAYS over the whole sample period (first sale to the sample end
     * date), whatever window is on screen: sample units received - official units sold (to the official end) - sample
     * units sold (after it) of the same items = what the sample leaves in stock on the sample end date, next to today's
     * actual stock (products.current_stock of the supplier's products). Per supplier when $supplierId is given (null
     * when that supplier has no sample purchases), else every sample supplier. Null unless status() says the sample is
     * loaded and fresh.
     *
     * @return array{received: int, sold: int, sample_sold: int, left: int, today: int, end: string, to: string}|null
     */
    public static function stockCheck(?string $supplierId = null, ?array $status = null, ?BaseConnection $db = null): ?array
    {
        $db ??= db_connect();
        $status ??= self::status($db);
        if (! $status['fresh']) {
            return null;
        }
        // Each item's sample supplier (one per item: its main supplier when the sample was made) and units received.
        $items = [];
        foreach ($db->table(self::LINES . ' l')->select('l.item_id, r.supplier_id, SUM(l.quantity) AS units', false)
            ->join(self::RECEIPTS . ' r', 'r.receipt_id = l.receipt_id')
            ->groupBy('l.item_id, r.supplier_id')->get()->getResultArray() as $r) {
            if ($supplierId === null || (string) $r['supplier_id'] === $supplierId) {
                $items[(string) $r['item_id']] = ($items[(string) $r['item_id']] ?? 0) + (int) $r['units'];
            }
        }
        if ($items === []) {
            return null;
        }
        $suppliers = array_values(array_unique(array_column($db->table(self::RECEIPTS)->distinct()->select('supplier_id')
            ->get()->getResultArray(), 'supplier_id')));
        $sold = 0;
        foreach (array_chunk(array_keys($items), 500) as $chunk) {
            $sold += (int) (self::officialSalesQuery($db, $status['end'])->select('SUM(si.quantity_sold) AS q', false)
                ->whereIn('si.item_id', $chunk)->get()->getRowArray()['q'] ?? 0);
        }
        $sampleSold = SampleSales::unitsSold(array_map('strval', array_keys($items)), $db);
        $today = (int) ($db->table('products')->select('SUM(current_stock) AS s', false)
            ->whereIn('supplier_id', $supplierId === null ? $suppliers : [$supplierId])->get()->getRowArray()['s'] ?? 0);
        $received = array_sum($items);

        return ['received' => $received, 'sold' => $sold, 'sample_sold' => $sampleSold, 'left' => $received - $sold - $sampleSold, 'today' => $today,
            'end' => (string) $status['end'], 'to' => (string) $status['to']];
    }

    /** The stock check as one sentence (page and PDF). */
    public static function stockText(array $c): string
    {
        return 'Sample units received ' . number_format($c['received']) . ' − units sold ' . number_format($c['sold']) . ' (official to ' . self::day($c['end']) . ')'
            . ' − sample units sold ' . number_format($c['sample_sold']) . ' (' . self::span(self::addDays($c['end'], 1), $c['to']) . ') = '
            . number_format($c['left']) . ' pieces left on ' . self::day($c['to']) . ' (actual stock today: ' . number_format($c['today']) . ').';
    }

    /**
     * The sample receipts that arrived between two dates (inclusive): one row per receipt, like
     * SupplierTrend::receivedOrders(). Empty unless status() says the sample is loaded and fresh.
     *
     * @return list<array{so_id: string, supplier: string, date: string, units: int, cents: int}>
     */
    public static function receivedReceipts(string $from, string $to, ?array $status = null, ?BaseConnection $db = null): array
    {
        $db ??= db_connect();
        $status ??= self::status($db);
        if (! $status['fresh']) {
            return [];
        }
        $rows = $db->table(self::RECEIPTS . ' r')
            ->select('r.receipt_no, r.supplier_id, r.arrival_date, SUM(l.quantity * l.unit_price) AS amount, SUM(l.quantity) AS units', false)
            ->join(self::LINES . ' l', 'l.receipt_id = r.receipt_id')
            ->where('r.arrival_date >=', $from)
            ->where('r.arrival_date <=', $to)
            ->groupBy('r.receipt_no, r.supplier_id, r.arrival_date')
            ->get()->getResultArray();

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['so_id' => (string) $r['receipt_no'], 'supplier' => (string) $r['supplier_id'], 'date' => substr((string) $r['arrival_date'], 0, 10), 'units' => (int) $r['units'], 'cents' => (int) round((float) $r['amount'] * 100)];
        }

        return $out;
    }
}
