<?php

namespace App\Libraries;

use App\Models\AppSettingModel;
use App\Models\NotificationModel;
use App\Models\SalesTransactionModel;

/**
 * Auditing > Cash Count: the drawer counted for the whole store, several times a day if wanted.
 * Each count covers from the previous count until it is saved (the very first: from the start of
 * that day).
 *
 *   expected = cash left in the drawer at the previous count (first count: the opening-float
 *              setting, ₱1,000 by default) + cash_amount of the non-voided sales in the period
 *
 * sales_transaction.cash_amount is the cash the store keeps from a sale (change already taken
 * out; for Cash + GCash only the cash part), so change given is never subtracted again. There is
 * no petty cash or cash refund record: returns marked "Refund issued" in the period are listed as
 * a warning instead (if cash was given back, the drawer looks short by that much).
 *
 * Saved counts are final (cash_count triggers). The owner is alerted (in-app and email) only when
 * the difference is more than the alert setting (₱50 by default). Email never blocks saving.
 */
final class CashCount
{
    public const DENOMINATIONS = [1000, 500, 200, 100, 50, 20];

    public const FLOAT_KEY     = 'cash_opening_float';
    public const THRESHOLD_KEY = 'cash_alert_threshold';
    public const DEFAULT_FLOAT     = 1000.0;
    public const DEFAULT_THRESHOLD = 50.0;

    public const MAX_NOTES = 100000;
    public const MAX_MONEY = 10000000;

    public const MOVED_ON = 'Another cash count was saved a moment ago. The figures below are updated: count again from them.';

    public static function openingFloat(): float
    {
        return (float) ((new AppSettingModel())->getValue(self::FLOAT_KEY) ?? self::DEFAULT_FLOAT);
    }

    public static function alertThreshold(): float
    {
        return (float) ((new AppSettingModel())->getValue(self::THRESHOLD_KEY) ?? self::DEFAULT_THRESHOLD);
    }

    public static function last(): ?array
    {
        return db_connect()->table('cash_count')->orderBy('cash_count_id', 'DESC')->limit(1)->get()->getRowArray() ?: null;
    }

    /**
     * The count that is open now: from the previous count (or the start of today) until $now.
     *
     * @return array{prev: ?array, since: string, first: bool, now: string, starting: float, cash_sales: float,
     *               receipts: int, expected: float, gcash: list<array>, gcash_total: float, cashiers: list<array>, refunds: list<array>}
     */
    public static function current(?string $now = null): array
    {
        $now   = $now ?? date('Y-m-d H:i:s');
        $prev  = self::last();
        $first = $prev === null;
        $since = $first ? substr($now, 0, 10) . ' 00:00:00' : (string) $prev['counted_at'];
        $start = $first ? self::openingFloat() : (float) $prev['cash_left'];

        $sales = db_connect()->table('sales_transaction st')
            ->select('st.sales_id, st.receipt_no, st.sale_date, st.cash_amount, st.gcash_amount, st.gcash_reference_no, st.user_id, u.full_name')
            ->join('users u', 'u.user_id = st.user_id', 'left')
            ->where($first ? 'st.sale_date >=' : 'st.sale_date >', $since)
            ->where('st.sale_date <=', $now)
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->orderBy('st.sale_date', 'ASC')->orderBy('st.sales_id', 'ASC')
            ->get()->getResultArray();

        $cash     = 0.0;
        $receipts = 0;
        $gcash    = [];
        $gTotal   = 0.0;
        $cashiers = [];
        foreach ($sales as $s) {
            $c = (float) $s['cash_amount'];
            if ($c > 0) {
                $cash += $c;
                $receipts++;
                $name = trim((string) ($s['full_name'] ?? '')) !== '' ? (string) $s['full_name'] : 'Unknown';
                $cashiers[$name] = ['name' => $name, 'receipts' => ($cashiers[$name]['receipts'] ?? 0) + 1, 'cash' => ($cashiers[$name]['cash'] ?? 0) + $c];
            }
            if ((float) $s['gcash_amount'] > 0) {
                $gTotal += (float) $s['gcash_amount'];
                $gcash[] = ['reference' => (string) $s['gcash_reference_no'], 'amount' => (float) $s['gcash_amount'], 'receipt_no' => (string) $s['receipt_no']];
            }
        }
        $cash = round($cash, 2);

        return [
            'prev'        => $prev,
            'since'       => $since,
            'first'       => $first,
            'now'         => $now,
            'starting'    => round($start, 2),
            'cash_sales'  => $cash,
            'receipts'    => $receipts,
            'expected'    => round($start + $cash, 2),
            'gcash'       => $gcash,
            'gcash_total' => round($gTotal, 2),
            'cashiers'    => array_values($cashiers),
            'refunds'     => self::refunds($since, $now, $first),
        ];
    }

    /** Returns marked "Refund issued" in the period: [receipt_no, when, qty]. */
    public static function refunds(string $since, string $now, bool $inclusive = false): array
    {
        $rows = db_connect()->table('inventory_log')
            ->select('notes, timestamp, quantity_changed')
            ->where('log_type', 'RETURN')
            ->where($inclusive ? 'timestamp >=' : 'timestamp >', $since)
            ->where('timestamp <=', $now)
            ->like('notes', 'Refund action: Refund Issued')
            ->orderBy('timestamp', 'ASC')->get()->getResultArray();

        return array_map(static fn ($r) => [
            'receipt_no' => preg_match('/Ref: (\S+)\s*$/', (string) $r['notes'], $m) ? $m[1] : null,
            'when'       => (string) $r['timestamp'],
            'qty'        => (int) $r['quantity_changed'],
        ], $rows);
    }

    /** Saved counts, newest first: everyone's (owner) or one user's (staff). */
    public static function history(?int $userId, int $limit = 30): array
    {
        $q = db_connect()->table('cash_count c')->select('c.*, u.full_name')->join('users u', 'u.user_id = c.counted_by', 'left')
            ->orderBy('c.cash_count_id', 'DESC')->limit($limit);
        if ($userId !== null) {
            $q->where('c.counted_by', $userId);
        }

        return $q->get()->getResultArray();
    }

    /** "Exact", "Short by ₱120.00", "Over by ₱5.00". */
    public static function differenceText(float $difference): string
    {
        $difference = round($difference, 2);
        if ($difference == 0.0) {
            return 'Exact';
        }

        return ($difference < 0 ? 'Short by ₱' : 'Over by ₱') . number_format(abs($difference), 2);
    }

    /**
     * Saves a count. $post: qty_1000 ... qty_20 (counts of notes), coins, cash_left, note, corrects_id,
     * and what the page showed: prev_id and expected (if either changed since, nothing is saved).
     *
     * @return array{id?: int, error?: string, field?: string, repeat?: bool, alerted?: bool}
     */
    public static function save(int $userId, array $post, ?string $onceKey, ?string $now = null): array
    {
        $qty = [];
        foreach (self::DENOMINATIONS as $d) {
            $v = trim(str_replace([',', ' '], '', (string) ($post['qty_' . $d] ?? '')));
            if ($v === '') {
                $v = '0';
            }
            if (! preg_match('/^\d{1,6}$/', $v) || (int) $v > self::MAX_NOTES) {
                return ['error' => 'Enter how many ₱' . number_format($d) . ' notes, as a whole number.', 'field' => 'qty_' . $d];
            }
            $qty[$d] = (int) $v;
        }
        $coins = PosCheckout::money($post['coins'] ?? '');
        if ($coins === null || $coins > self::MAX_MONEY) {
            return ['error' => 'Coins: use numbers only, with up to 2 decimals.', 'field' => 'coins'];
        }
        $counted = $coins;
        foreach ($qty as $d => $n) {
            $counted += $d * $n;
        }
        $counted = round($counted, 2);

        if (trim((string) ($post['cash_left'] ?? '')) === '') {
            return ['error' => 'Enter the cash left in the drawer (the change money kept for the next count; 0 if none).', 'field' => 'cash_left'];
        }
        $left = PosCheckout::money($post['cash_left']);
        if ($left === null) {
            return ['error' => 'Cash left in drawer: use numbers only, with up to 2 decimals.', 'field' => 'cash_left'];
        }
        if ($left > $counted) {
            return ['error' => "Cash left in drawer can't be more than the cash counted (₱" . number_format($counted, 2) . ').', 'field' => 'cash_left'];
        }
        $note = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($post['note'] ?? ''))), 0, 255);

        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'cash_count', $userId)) {
            return ['repeat' => true];
        }

        $now     = $now ?? date('Y-m-d H:i:s');
        $current = self::current($now);
        $prevId  = $current['prev'] ? (int) $current['prev']['cash_count_id'] : 0;
        if ((string) ($post['prev_id'] ?? '') !== (string) $prevId) {
            $db->transRollback();

            return ['error' => self::MOVED_ON];
        }
        if (isset($post['expected']) && round((float) $post['expected'], 2) !== $current['expected']) {
            $db->transRollback();

            return ['error' => 'A sale was made while you were counting. Expected in drawer is now ₱' . number_format($current['expected'], 2) . ': check the count and save again.'];
        }

        $difference = round($counted - $current['expected'], 2);
        if ($difference != 0.0 && $note === '') {
            $db->transRollback();

            return ['error' => 'Add a note: the count is ' . strtolower(self::differenceText($difference)) . '.', 'field' => 'note'];
        }
        $corrects = (int) ($post['corrects_id'] ?? 0);
        if ($corrects > 0 && ! $db->table('cash_count')->where('cash_count_id', $corrects)->countAllResults()) {
            $corrects = 0;
        }

        $row = [
            'prev_count_id' => $prevId,
            'count_date'    => substr($now, 0, 10),
            'period_start'  => $current['since'],
            'counted_at'    => $now,
            'counted_by'    => $userId,
            'starting_cash' => $current['starting'],
            'cash_sales'    => $current['cash_sales'],
            'cash_receipts' => $current['receipts'],
            'expected_cash' => $current['expected'],
            'coins'         => $coins,
            'counted_cash'  => $counted,
            'difference'    => $difference,
            'cash_left'     => $left,
            'cash_removed'  => round($counted - $left, 2),
            'gcash_total'   => $current['gcash_total'],
            'note'          => $note === '' ? null : $note,
            'corrects_id'   => $corrects > 0 ? $corrects : null,
        ];
        foreach ($qty as $d => $n) {
            $row['qty_' . $d] = $n;
        }
        $db->table('cash_count')->insert($row);
        $id = (int) $db->insertID();
        OnceToken::complete($onceKey, 'cash_count', $id);
        $db->transComplete();
        if (! $db->transStatus()) {
            // The UNIQUE prev_count_id refused it: someone saved a count from the same starting point first.
            return ['error' => self::MOVED_ON];
        }

        $alerted = abs($difference) > self::alertThreshold();
        if ($alerted) {
            self::alertOwner($row + ['cash_count_id' => $id]);
        }

        return ['id' => $id, 'difference' => $difference, 'alerted' => $alerted];
    }

    /** Owner-only: the opening float and the alert threshold. */
    public static function saveSettings(int $userId, $float, $threshold): ?string
    {
        $f = PosCheckout::money($float);
        $t = PosCheckout::money($threshold);
        if ($f === null || $f > self::MAX_MONEY) {
            return 'Opening float: use numbers only, with up to 2 decimals.';
        }
        if ($t === null || $t > self::MAX_MONEY) {
            return 'Alert amount: use numbers only, with up to 2 decimals.';
        }
        $settings = new AppSettingModel();
        $settings->setValue(self::FLOAT_KEY, number_format($f, 2, '.', ''), $userId);
        $settings->setValue(self::THRESHOLD_KEY, number_format($t, 2, '.', ''), $userId);

        return null;
    }

    private static function alertOwner(array $row): void
    {
        $who   = (string) (db_connect()->table('users')->select('full_name')->where('user_id', $row['counted_by'])->get()->getRow()->full_name ?? 'Someone');
        $title = 'Cash count ' . strtolower(self::differenceText((float) $row['difference']));
        $msg   = $who . ' counted the drawer on ' . date('M j, Y g:i A', strtotime($row['counted_at'])) . ': expected ₱' . number_format((float) $row['expected_cash'], 2)
            . ', counted ₱' . number_format((float) $row['counted_cash'], 2) . '. Note: ' . ($row['note'] ?? '—');

        try {
            (new NotificationModel())->push('Admin', 'Cash count', $title, $msg, null, 'staff_activity', '/admin/auditing?tab=cash');
        } catch (\Throwable $e) {
            log_message('error', 'Cash count notification failed: ' . $e->getMessage());
        }
        try {
            (new EmailNotifier())->toRole('Admin', $title, $msg . "\n\nSee Auditing > Cash Count: " . site_url('admin/auditing?tab=cash'));
        } catch (\Throwable $e) {
            log_message('error', 'Cash count email failed: ' . $e->getMessage());
        }
    }
}
