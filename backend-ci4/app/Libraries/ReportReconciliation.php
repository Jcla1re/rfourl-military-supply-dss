<?php

namespace App\Libraries;

use App\Models\SalesTransactionModel;

/**
 * Does what Sales & Demand Trends shows add up with Reports? Read-only: every check re-reads the figure by another
 * route and compares it with what the page shows. A line that passes says so in the page ("Matches Reports: ₱X");
 * one that does not says so just as plainly, with both numbers.
 *
 *  - Items (Overview, Products): Reports have no item totals, so the shown units are compared with the sale lines of
 *    the receipts the Sales Journal lists (not voided), read with a separate query.
 *
 * The Procurement Report's supplier total counts orders PLACED in the period, which is a different rule from the
 * Purchases Journal (orders received); it is labelled that way and not compared.
 */
class ReportReconciliation
{
    /** @return array{ok: bool, text: string, shown: float, reports: float} */
    public static function items(string $name, int $shown, int $reports): array
    {
        $ok = $shown === $reports;

        return [
            'ok' => $ok, 'shown' => $shown, 'reports' => $reports,
            'text' => $ok
                ? 'Totals check passed: ' . number_format($reports) . ' items, the same as the sale lines of the Sales Journal receipts.'
                : "Totals check failed: {$name} shows " . number_format($shown) . ' items, the Sales Journal receipts have ' . number_format($reports) . '.',
        ];
    }

    /**
     * Items on the sale lines of the (not voided) receipts dated $from..$to, all items or one. A separate query from
     * the page's own, written against the tables.
     */
    public static function units(string $from, string $to, ?string $itemId = null): int
    {
        $sql    = 'SELECT COALESCE(SUM(si.quantity_sold), 0) AS n FROM sales_item si JOIN sales_transaction st ON st.sales_id = si.sales_id'
            . ' WHERE ' . SalesTransactionModel::notVoided('st') . ' AND st.sale_date >= ? AND st.sale_date < ?';
        $params = [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];
        if ($itemId !== null && $itemId !== '') {
            $sql     .= ' AND si.item_id = ?';
            $params[] = $itemId;
        }

        return (int) db_connect()->query($sql, $params)->getRow()->n;
    }

    /** All-time units of one item (the Products tab's "Product performance"). */
    public static function itemUnitsAllTime(string $itemId): int
    {
        return self::units('1900-01-01', '2999-12-31', $itemId);
    }

    /** Overview: "Items sold in <year>" against the receipts, and against the chart behind it. */
    public static function overview(int $unitsShown, array $monthly, string $from, string $to, ?string $itemId): array
    {
        $check         = self::items('Items sold', $unitsShown, self::units($from, $to, $itemId));
        $chart         = (int) array_sum($monthly);
        $check['chart'] = $chart === $unitsShown;
        if (! $check['chart']) {
            $check['ok']   = false;
            $check['text'] = 'Totals check failed: Items sold shows ' . number_format($unitsShown) . ' items, the monthly chart adds up to ' . number_format($chart) . '.';
        }

        return $check;
    }

    /**
     * Products: every top seller's units against the receipts.
     *
     * @param list<array{item_id: string, units_sold: int|string}> $top
     */
    public static function products(array $top): array
    {
        $bad = [];
        foreach ($top as $t) {
            $real = self::itemUnitsAllTime((string) $t['item_id']);
            if ((int) $t['units_sold'] !== $real) {
                $bad[] = (string) $t['item_id'] . ' shows ' . number_format((int) $t['units_sold']) . ', receipts have ' . number_format($real);
            }
        }

        return $bad === []
            ? ['ok' => true, 'text' => 'Totals check passed: each top seller matches the sale lines of the Sales Journal receipts.']
            : ['ok' => false, 'text' => 'Totals check failed: ' . implode('; ', $bad) . '.'];
    }
}
