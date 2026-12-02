<?php

namespace App\Libraries;

use App\Models\InventoryLogModel;
use App\Models\ProductModel;

/**
 * Auditing > Stock Card: every time one item's stock went in or out (inventory_log), with the
 * running balance, for a date range. Read-only.
 *
 * Stock movements exist only from go-live (the first inventory_log row): sales imported from
 * before that are in Reports but never moved stock in this system, so the card says so.
 *
 * The first row is "Balance brought forward (<the day before the range>)", or the item's opening
 * balance when the range starts at or before it. The footer compares the closing balance with
 * the item's current stock when nothing moved after the range, and the log's latest balance with
 * the current stock always (a mismatch means stock was changed without a log entry).
 */
final class StockCard
{
    /** Notes of the rows that set an item's opening stock (seed command, Add item). */
    private const OPENING_NOTES = ['Opening balance', 'Initial stock on item creation'];

    /** The date of the first inventory_log row (go-live), or null when the log is empty. */
    public static function goLive(): ?string
    {
        $row = db_connect()->table('inventory_log')->selectMin('timestamp', 'first')->get()->getRowArray();

        return ! empty($row['first']) ? substr((string) $row['first'], 0, 10) : null;
    }

    /**
     * The items for the picker: active items, then archived ones that have movements; by name, then size.
     *
     * @return list<array{item_id: string, label: string}>
     */
    public static function items(): array
    {
        $db       = db_connect();
        $withLog  = array_flip(array_column($db->table('inventory_log')->distinct()->select('item_id')->get()->getResultArray(), 'item_id'));
        $products = $db->table('products')->select('item_id, item_name, size, is_active')->get()->getResultArray();
        $products = array_values(array_filter($products, static fn ($p) => (int) $p['is_active'] === 1 || isset($withLog[$p['item_id']])));
        usort($products, static fn ($a, $b) => [(int) $b['is_active'], mb_strtolower((string) $a['item_name']), ProductModel::sizeKey($a['size'] ?? null)]
            <=> [(int) $a['is_active'], mb_strtolower((string) $b['item_name']), ProductModel::sizeKey($b['size'] ?? null)]);

        return array_map(static fn ($p) => ['item_id' => (string) $p['item_id'], 'label' => self::itemLabel($p)], $products);
    }

    /** "A Pants · Size L · #0712" (archived items say so). */
    public static function itemLabel(array $p): string
    {
        return ProductModel::nameWithSize($p) . ' · #' . $p['item_id'] . ((int) ($p['is_active'] ?? 1) === 1 ? '' : ' (archived)');
    }

    /**
     * The card for one item and range, or null when the item does not exist.
     * $staff: notes without peso amounts (staff see quantities only).
     */
    public static function build(string $itemId, string $from, string $to, bool $staff = false): ?array
    {
        $db      = db_connect();
        $product = $db->table('products')->where('item_id', $itemId)->get()->getRowArray();
        if (! $product) {
            return null;
        }

        $start = $from . ' 00:00:00';
        $end   = $to . ' 23:59:59';
        $log   = static fn () => $db->table('inventory_log l')
            ->select('l.*, u.full_name')
            ->join('users u', 'u.user_id = l.user_id', 'left')
            ->where('l.item_id', $itemId);

        $before = $log()->where('l.timestamp <', $start)->orderBy('l.timestamp', 'DESC')->orderBy('l.log_id', 'DESC')->limit(1)->get()->getRowArray();
        $rows   = $log()->where('l.timestamp >=', $start)->where('l.timestamp <=', $end)->orderBy('l.timestamp', 'ASC')->orderBy('l.log_id', 'ASC')->get()->getResultArray();
        $after  = $db->table('inventory_log')->where('item_id', $itemId)->where('timestamp >', $end)->countAllResults();
        $latest = $db->table('inventory_log')->where('item_id', $itemId)->orderBy('timestamp', 'DESC')->orderBy('log_id', 'DESC')->limit(1)->get()->getRowArray();
        $next   = null;
        if (! $before && $rows === []) {
            $next = $db->table('inventory_log')->where('item_id', $itemId)->where('timestamp >', $end)->orderBy('timestamp', 'ASC')->orderBy('log_id', 'ASC')->limit(1)->get()->getRowArray();
        }

        // The opening line: brought forward from before the range, or the item's opening balance.
        $current = (int) $product['current_stock'];
        if ($before) {
            $forward = (int) $before['stock_after_change'];
            $label   = 'Balance brought forward (' . date('M j, Y', strtotime($from . ' -1 day')) . ')';
        } elseif ($rows !== [] && self::isOpening($rows[0])) {
            $opening = array_shift($rows);
            $forward = (int) $opening['stock_after_change'];
            $label   = 'Opening balance (' . date('M j, Y', strtotime((string) $opening['timestamp'])) . ')';
        } elseif ($rows !== []) {
            $forward = (int) $rows[0]['stock_after_change'] - (int) $rows[0]['quantity_changed'];
            $label   = 'Balance brought forward (' . date('M j, Y', strtotime($from . ' -1 day')) . ')';
        } elseif ($next) {
            $forward = (int) $next['stock_after_change'] - (int) $next['quantity_changed'];
            $label   = 'Balance brought forward (' . date('M j, Y', strtotime($from . ' -1 day')) . ')';
        } else {
            $forward = $latest ? (int) $latest['stock_after_change'] : $current;
            $label   = 'Balance brought forward (' . date('M j, Y', strtotime($from . ' -1 day')) . ')';
        }

        $refs  = self::references($rows);
        $lines = [];
        $in    = 0;
        $out   = 0;
        foreach ($rows as $r) {
            $qty     = (int) $r['quantity_changed'];
            $in     += max(0, $qty);
            $out    += max(0, -$qty);
            [$reference, $note] = self::describe($r, $refs, $staff);
            $lines[] = [
                'when'      => (string) $r['timestamp'],
                'type'      => (string) $r['log_type'],
                'label'     => InventoryLogModel::LABELS[$r['log_type']] ?? ucwords(strtolower(str_replace('_', ' ', (string) $r['log_type']))),
                'reference' => $reference,
                'in'        => $qty > 0 ? $qty : null,
                'out'       => $qty < 0 ? -$qty : null,
                'balance'   => (int) $r['stock_after_change'],
                'by'        => (string) ($r['full_name'] ?? ''),
                'note'      => $note,
            ];
        }
        $closing = $lines !== [] ? end($lines)['balance'] : $forward;

        $goLive = self::goLive();

        return [
            'item'          => $product,
            'item_label'    => ProductModel::nameWithSize($product),
            'from'          => $from,
            'to'            => $to,
            'forward_label' => $label,
            'forward'       => $forward,
            'rows'          => $lines,
            'in'            => $in,
            'out'           => $out,
            'closing'       => $closing,
            'current_stock' => $current,
            'moved_after'   => $after,
            // Only meaningful when nothing moved after the range: then closing should be today's stock.
            'matches'       => $after === 0 ? $closing === $current : null,
            // The log's own latest balance against today's stock, whatever the range.
            'log_balance'   => $latest ? (int) $latest['stock_after_change'] : null,
            'log_mismatch'  => $latest !== null && (int) $latest['stock_after_change'] !== $current,
            'no_movements'  => $latest === null,
            'go_live'       => $goLive,
        ];
    }

    /** "Stock movements are recorded from go-live (Oct 28, 2026)…", or null while the log is empty. */
    public static function goLiveNote(?string $goLive): ?string
    {
        return $goLive === null ? null
            : 'Stock movements are recorded from go-live (' . date('M j, Y', strtotime($goLive)) . "). Sales before that are in Reports but didn't move stock in this system.";
    }

    /** CSV of the card: the brought-forward line, every movement, then the totals. UTF-8 with a BOM (Excel). */
    public static function csv(array $card): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static fn (array $row) => fputcsv($out, array_map(static fn ($v) => self::safe((string) $v), $row), ',', '"', '\\');
        $put(['Stock card', $card['item_label'] . ' (#' . $card['item']['item_id'] . ')', $card['from'] . ' to ' . $card['to']]);
        $put(['Date & time', 'Type', 'Reference', 'In', 'Out', 'Balance', 'By', 'Note']);
        $put([$card['forward_label'], '', '', '', '', $card['forward'], '', '']);
        foreach ($card['rows'] as $r) {
            $put([date('Y-m-d H:i', strtotime($r['when'])), $r['label'], $r['reference'], $r['in'] ?? '', $r['out'] ?? '', $r['balance'], $r['by'], $r['note']]);
        }
        $put(['Brought forward ' . $card['forward'] . ' · In ' . $card['in'] . ' · Out ' . $card['out'], '', '', $card['in'], $card['out'], $card['closing'], 'Closing balance', self::checkText($card)]);
        if ($note = self::goLiveNote($card['go_live'])) {
            $put([$note]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** The footer's check: "Closing balance = current stock ✓", a warning, or why there is nothing to compare. */
    public static function checkText(array $card): string
    {
        if ($card['log_mismatch']) {
            return 'Warning: the log says ' . $card['log_balance'] . ' but current stock is ' . $card['current_stock'] . ' (stock was changed without a log entry).';
        }
        if ($card['matches'] === true) {
            return 'Closing balance = current stock ✓';
        }
        if ($card['matches'] === false) {
            return 'Warning: closing balance ' . $card['closing'] . ' is not the current stock (' . $card['current_stock'] . ').';
        }

        return 'Stock moved after this range (' . $card['moved_after'] . ' ' . ($card['moved_after'] === 1 ? 'movement' : 'movements') . '); current stock is ' . $card['current_stock'] . '.';
    }

    private static function isOpening(array $row): bool
    {
        foreach (self::OPENING_NOTES as $prefix) {
            if (str_starts_with((string) ($row['notes'] ?? ''), $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Receipt numbers, PO / DR numbers and count statuses for the rows, in three queries. */
    private static function references(array $rows): array
    {
        $db       = db_connect();
        $salesIds = [];
        $soIds    = [];
        $countIds = [];
        foreach ($rows as $r) {
            if ($r['log_type'] === 'SALE' && preg_match('/sales_id=(\d+)/', (string) $r['notes'], $m)) {
                $salesIds[] = (int) $m[1];
            }
            if (! empty($r['reference_so_id'])) {
                $soIds[] = (string) $r['reference_so_id'];
            }
            if ($r['log_type'] === 'STOCK_COUNT' && preg_match('/^Count #(\d+)/', (string) $r['notes'], $m)) {
                $countIds[] = (int) $m[1];
            }
        }

        $receipts = $salesIds === [] ? [] : array_column($db->table('sales_transaction')->select('sales_id, receipt_no')->whereIn('sales_id', array_unique($salesIds))->get()->getResultArray(), 'receipt_no', 'sales_id');
        $orders   = $soIds === [] ? [] : array_column($db->table('stock_order')->select('so_id, po_number, dr_number')->whereIn('so_id', array_unique($soIds))->get()->getResultArray(), null, 'so_id');
        $counts   = $countIds === [] || ! $db->tableExists('stock_count') ? [] : array_column($db->table('stock_count')->select('count_id, status')->whereIn('count_id', array_unique($countIds))->get()->getResultArray(), 'status', 'count_id');

        return ['receipts' => $receipts, 'orders' => $orders, 'counts' => $counts];
    }

    /** @return array{0: string, 1: string} [reference, note] ("—" when there is none) */
    private static function describe(array $r, array $refs, bool $staff): array
    {
        $notes = trim((string) ($r['notes'] ?? ''));

        switch ($r['log_type']) {
            case 'SALE':
                $id = preg_match('/sales_id=(\d+)/', $notes, $m) ? (int) $m[1] : null;

                return [$id !== null && isset($refs['receipts'][$id]) ? 'Receipt #' . $refs['receipts'][$id] : ($id !== null ? 'Sale ' . $id : '—'), '—'];

            case 'RESTOCK':
                $o = $refs['orders'][$r['reference_so_id'] ?? ''] ?? null;
                $ref = $o ? implode(' · ', array_filter([$o['po_number'] ?? null, $o['dr_number'] ?? null])) : '';

                return [$ref !== '' ? $ref : (string) ($r['reference_so_id'] ?? '—'), '—'];

            case 'RETURN':
                $ref    = preg_match('/Ref: (\S+)\s*$/', $notes, $m) ? 'Receipt #' . $m[1] : '—';
                $reason = preg_match('/Reason: (.*?)\. Refund action:/', $notes, $m) ? trim($m[1]) : '';
                $refund = preg_match('/Refund action: (.*?)(\. Ref:|$)/', $notes, $m) ? trim($m[1]) : '';
                $parts  = array_filter([$reason, $refund], static fn ($p) => $p !== '' && $p !== '—');

                return [$ref, $parts !== [] ? implode(' · ', array_map(static fn ($p) => ucfirst(mb_strtolower($p)), $parts)) : ($notes !== '' ? $notes : '—')];

            case 'STOCK_COUNT':
                if (preg_match('/^Count #(\d+)(?: · (.*))?$/u', $notes, $m)) {
                    $status = $refs['counts'][(int) $m[1]] ?? null;

                    return ['Count #' . $m[1], implode(' · ', array_filter([$status, $m[2] ?? ''])) ?: '—'];
                }

                return ['—', $notes !== '' ? $notes : '—'];

            case 'SALE_VOID':
                if (preg_match('/#(\d+) voided(?:, duplicate of #(\d+))?/', $notes, $m)) {
                    return ['Receipt #' . $m[1], isset($m[2]) ? 'Duplicate of #' . $m[2] : 'Voided'];
                }

                return ['—', $notes !== '' ? $notes : '—'];

            default:
                if ($staff) {
                    $notes = trim((string) preg_replace('/\.?\s*Est\. loss: ₱[\d.,]+/u', '', $notes));
                }

                return ['—', $notes !== '' ? $notes : '—'];
        }
    }

    /** A cell that starts like a formula is written as text (CSV injection). */
    private static function safe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) ? "'" . $value : $value;
    }
}
