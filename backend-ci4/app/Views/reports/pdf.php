<?php
/**
 * The Reports PDF (same style as the sales PDF). Variables from ReportsController::pdf():
 * $type, $from, $to, $group (day | week | month; day when missing), $report, $generatedAt.
 *
 * The journals are one small table per page ($rowsPerPage rows, then $newPage() starts the next
 * page with the header again), not one long table split across pages: Dompdf holds the whole
 * document in memory and a long split table costs far more (a year's Sales Journal ~120MB,
 * several years over 512MB).
 *
 * Money in tables: the peso sign once, in the column header ("Gross (₱)"); the cells are plain
 * numbers. The Period Summary's statement and the Inventory Value totals keep "₱8,090.00".
 */
use App\Libraries\AccountingReports;

$group       = AccountingReports::group($group ?? 'day');
$peso        = static fn (float $n): string => '₱' . number_format($n, 2);
$num         = static fn (float $n): string => number_format($n, 2);
$periodText  = date('F j, Y', strtotime($from)) . ($from === $to ? '' : ' to ' . date('F j, Y', strtotime($to)));
$rowsPerPage = 22; // fits one landscape A4 page with the heading, even with void labels
$newPage     = static fn (string $head): string => '</tbody></table><table class="page">' . $head . '<tbody>';
$n           = 0; // rows printed so far
$plural      = static fn (int $c, string $one, string $many): string => number_format($c) . ' ' . ($c === 1 ? $one : $many);
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1c1c1c; }
    h1 { font-size: 16px; margin: 0 0 2px; }
    h2 { font-size: 12px; margin: 22px 0 4px; }
    .sub { color: #555; margin-bottom: 12px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #3d5230; color: #fff; }
    .num { text-align: right; white-space: nowrap; }
    .page { page-break-before: always; }
    tr.sub-row td { background: #f7f6f2; font-weight: bold; }
    tr.total-row td { background: #e4efdf; font-weight: bold; font-size: 11px; }
    /* Period Summary: one column of groups, plain tables only (no flex / grid) so Dompdf lays it out reliably */
    .ps-label { font-size: 10.5px; font-weight: normal; color: #3A4030; margin-top: 10px; }
    .ps-group { margin-top: 20px; }
    .ps-heading { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: .06em; color: #5C6152; padding-bottom: 5px; border-bottom: 1px solid #9A9C8F; }
    .ps-subhead { margin-top: 12px; }
    table.ps td { border: 0; border-bottom: 1px solid #E3E0D7; padding: 7px 0; font-weight: normal; }
    table.ps td.ps-value { width: 40%; text-align: right; white-space: nowrap; }
    table.ps td.ps-indent { padding-left: 14px; }
    table.ps tr.ps-last td { border-bottom: 0; }
    table.ps tr.ps-total td { border-top: 1px solid #1F2617; border-bottom: 0; font-weight: bold; }
    table.ps tr.ps-bold td { font-weight: bold; }
    table.ps tr.ps-profit td { color: #2F5A27; }
    .pill { background: #EAF1E3; color: #2F5A27; font-size: 8.5px; font-weight: bold; padding: 1px 5px; }
    .ps-note { margin-top: 8px; font-size: 8.5px; color: #5C6152; }
    .caption { color: #5C6152; font-size: 9px; margin: 0 0 6px; }
    .rp-dup { background: #fde8e8; color: #8a1c1c; font-size: 7px; font-weight: bold; text-transform: uppercase; padding: 1px 4px; }
    .foot { margin-top: 14px; color: #777; font-size: 9px; }
</style>
</head>
<body>
    <h1>RfourL Military Supply &mdash; <?= esc(AccountingReports::TYPES[$type]) ?></h1>
    <?php if ($type === 'inventory'): ?>
        <div class="sub">As of <?= esc(date('F j, Y g:i A', strtotime($report['as_of']))) ?> &middot; Generated <?= esc($generatedAt) ?></div>
    <?php else: ?>
        <div class="sub">Period: <?= esc($periodText) ?><?= $group !== 'day' ? ' &middot; By ' . esc($group) : '' ?> &middot; Generated <?= esc($generatedAt) ?></div>
    <?php endif; ?>

    <?php if ($type === 'sales'): ?>
        <?php $rows = $report['rows']; $groups = array_column($report['groups'], null, 'key'); ?>
        <?php $head = '<thead><tr><th>Receipt No.</th><th>OR No.</th><th>Date &amp; Time</th><th>Cashier</th><th class="num">Gross (₱)</th><th class="num">Discount (₱)</th><th class="num">Net (₱)</th><th class="num">Cash (₱)</th><th class="num">GCash (₱)</th></tr></thead>'; ?>
        <table>
            <?= $head ?>
            <tbody>
                <?php if ($rows === []): ?><tr><td colspan="9">No sales in this period.</td></tr><?php endif; ?>
                <?php foreach ($rows as $i => $r): ?>
                    <?php $strike = $r['voided'] !== null ? ' style="text-decoration:line-through;color:#8a8a8a"' : ''; ?>
                    <tr>
                        <td>#<?= esc($r['receipt_no']) ?><?= view('partials/_void_label', ['voidLabel' => $r['voided']]) ?></td>
                        <td><?= $r['or_number'] !== null ? esc($r['or_number']) : '—' ?><?php if (! empty($r['duplicate'])): ?> <span class="rp-dup">duplicate</span><?php endif; ?></td>
                        <td><?= esc(date('M j, Y', strtotime($r['date']))) ?> <?= esc($r['time']) ?></td>
                        <td><?= esc($r['cashier'] !== '' ? $r['cashier'] : '—') ?></td>
                        <td class="num"<?= $strike ?>><?= $num($r['gross']) ?></td><td class="num"<?= $strike ?>><?= $num($r['discount']) ?></td><td class="num"<?= $strike ?>><?= $num($r['net']) ?></td><td class="num"<?= $strike ?>><?= $num($r['cash']) ?></td><td class="num"<?= $strike ?>><?= $num($r['gcash']) ?></td>
                    </tr>
                    <?php if (++$n % $rowsPerPage === 0): ?><?= $newPage($head) ?><?php endif; ?>
                    <?php if (! isset($rows[$i + 1]) || $rows[$i + 1]['group'] !== $r['group']): ?>
                        <?php $d = $groups[$r['group']]; ?>
                        <tr class="sub-row">
                            <td colspan="4">Subtotal &middot; <?= esc(AccountingReports::subtotalLabel($group, $d['label'])) ?> (<?= $plural((int) $d['count'], 'receipt', 'receipts') ?>)</td>
                            <td class="num"><?= $num($d['gross']) ?></td><td class="num"><?= $num($d['discount']) ?></td><td class="num"><?= $num($d['net']) ?></td><td class="num"><?= $num($d['cash']) ?></td><td class="num"><?= $num($d['gcash']) ?></td>
                        </tr>
                        <?php if (++$n % $rowsPerPage === 0): ?><?= $newPage($head) ?><?php endif; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php $t = $report['total']; ?>
                <tr class="total-row">
                    <td colspan="4">Period total (<?= $plural((int) $t['count'], 'receipt', 'receipts') ?>)</td>
                    <td class="num"><?= $num($t['gross']) ?></td><td class="num"><?= $num($t['discount']) ?></td><td class="num"><?= $num($t['net']) ?></td><td class="num"><?= $num($t['cash']) ?></td><td class="num"><?= $num($t['gcash']) ?></td>
                </tr>
            </tbody>
        </table>

    <?php elseif ($type === 'purchases'): ?>
        <?php $rows = $report['rows']; $groups = array_column($report['groups'], null, 'key'); ?>
        <?php $head = '<thead><tr><th>PO No.</th><th>DR No.</th><th>Supplier</th><th>Date Received</th><th class="num">Items</th><th class="num">Amount (₱)</th></tr></thead>'; ?>
        <table>
            <?= $head ?>
            <tbody>
                <?php if ($rows === []): ?><tr><td colspan="6">No orders were received in this period.</td></tr><?php endif; ?>
                <?php foreach ($rows as $i => $r): ?>
                    <tr>
                        <td><?= esc($r['po_number'] ?? '—') ?></td>
                        <td><?= esc($r['dr_number'] ?? '—') ?></td>
                        <td><?= esc($r['supplier'] !== '' ? $r['supplier'] : '—') ?></td>
                        <td><?= esc(date('M j, Y', strtotime($r['received']))) ?></td>
                        <td class="num"><?= (int) $r['items'] ?></td>
                        <td class="num"><?= $num($r['amount']) ?></td>
                    </tr>
                    <?php if (++$n % $rowsPerPage === 0): ?><?= $newPage($head) ?><?php endif; ?>
                    <?php if (! isset($rows[$i + 1]) || $rows[$i + 1]['group'] !== $r['group']): ?>
                        <?php $g = $groups[$r['group']]; ?>
                        <tr class="sub-row">
                            <td colspan="4">Subtotal &middot; <?= esc(AccountingReports::subtotalLabel($group, $g['label'])) ?> (<?= $plural((int) $g['count'], 'order', 'orders') ?>)</td>
                            <td></td>
                            <td class="num"><?= $num($g['amount']) ?></td>
                        </tr>
                        <?php if (++$n % $rowsPerPage === 0): ?><?= $newPage($head) ?><?php endif; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="4">Period total (<?= $plural((int) $report['total']['count'], 'order', 'orders') ?>)</td>
                    <td></td>
                    <td class="num"><?= $num($report['total']['amount']) ?></td>
                </tr>
            </tbody>
        </table>

    <?php elseif ($type === 'summary'): ?>
        <?php
        // One row of a group: the label from AccountingReports::SUMMARY_LINES, the value, and row / label classes.
        $psRow = static fn (string $key, string $value, string $row = '', string $label = '', string $after = ''): string =>
            '<tr' . ($row !== '' ? ' class="' . $row . '"' : '') . '><td' . ($label !== '' ? ' class="' . $label . '"' : '') . '>'
            . esc(AccountingReports::SUMMARY_LINES[$key]) . $after . '</td><td class="ps-value">' . esc($value) . '</td></tr>';
        $pill  = $report['margin'] !== null ? ' <span class="pill">' . esc(AccountingReports::marginText($report['margin'])) . ' margin</span>' : '';
        $notes = array_filter([AccountingReports::estimatedNote($report), AccountingReports::noCostNote($report)]);
        $first = ['day' => 'Day', 'week' => 'Week (Mon – Sun)', 'month' => 'Month'][$group];
        ?>
        <div class="ps-label"><?= esc(AccountingReports::SUMMARY_LABEL) ?></div>

        <div class="ps-group">
            <div class="ps-heading">Sales and profit</div>
            <table class="ps"><tbody>
                <?= $psRow('sales', $peso($report['sales'])) ?>
                <?= $psRow('discounts', $peso($report['discounts']), 'ps-last') ?>
                <?= $psRow('net_sales', $peso($report['net_sales']), 'ps-total') ?>
                <?= $psRow('cogs', $peso($report['cogs']), AccountingReports::hasNoCost($report) ? '' : 'ps-last') ?>
                <?php if (AccountingReports::hasNoCost($report)): ?><?= $psRow('no_cost', $peso($report['no_cost_sales']), 'ps-last') ?><?php endif; ?>
                <?= $psRow('gross_profit', $peso($report['gross_profit']), 'ps-total ps-profit', '', $pill) ?>
            </tbody></table>
            <?php foreach ($notes as $note): ?><div class="ps-note"><?= esc($note) ?></div><?php endforeach; ?>
            <div class="ps-heading ps-subhead">Net sales received as</div>
            <table class="ps"><tbody>
                <?= $psRow('cash', $peso($report['cash']), '', 'ps-indent') ?>
                <?= $psRow('gcash', $peso($report['gcash']), 'ps-last', 'ps-indent') ?>
            </tbody></table>
        </div>

        <div class="ps-group">
            <div class="ps-heading">Purchases</div>
            <table class="ps"><tbody>
                <?= $psRow('purchases', $peso($report['purchases']), 'ps-last ps-bold') ?>
            </tbody></table>
        </div>

        <div class="ps-group">
            <div class="ps-heading">Counts</div>
            <table class="ps"><tbody>
                <?= $psRow('receipts', number_format($report['receipts'])) ?>
                <?= $psRow('orders', number_format($report['orders']), 'ps-last') ?>
            </tbody></table>
        </div>

        <h2>Breakdown by <?= esc($group) ?></h2>
        <div class="caption"><?= esc(AccountingReports::GROUP_CAPTIONS[$group]) ?></div>
        <?php $head = '<thead><tr><th>' . esc($first) . '</th><th class="num">Receipts</th><th class="num">Net sales (₱)</th><th class="num">Cost of items sold (₱)</th><th class="num">Gross profit (₱)</th><th class="num">Margin</th></tr></thead>'; ?>
        <table>
            <?= $head ?>
            <tbody>
                <?php if ($report['breakdown'] === []): ?><tr><td colspan="6">No sales in this period.</td></tr><?php endif; ?>
                <?php foreach ($report['breakdown'] as $b): ?>
                    <tr>
                        <td><?= esc($b['label']) ?></td>
                        <td class="num"><?= number_format($b['receipts']) ?></td>
                        <td class="num"><?= $num($b['net_sales']) ?></td>
                        <td class="num"><?= $num($b['cogs']) ?></td>
                        <td class="num"><?= $num($b['gross_profit']) ?></td>
                        <td class="num"><?= esc(AccountingReports::marginText($b['margin'])) ?></td>
                    </tr>
                    <?php if (++$n % 40 === 0): ?><?= $newPage($head) ?><?php endif; ?>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td>Total</td>
                    <td class="num"><?= number_format($report['receipts']) ?></td>
                    <td class="num"><?= $num($report['net_sales']) ?></td>
                    <td class="num"><?= $num($report['cogs']) ?></td>
                    <td class="num"><?= $num($report['gross_profit']) ?></td>
                    <td class="num"><?= esc(AccountingReports::marginText($report['margin'])) ?></td>
                </tr>
            </tbody>
        </table>

    <?php else: ?>
        <?php $v = $report; ?>
        <div class="ps-group">
            <table class="ps"><tbody>
                <tr><td>Value at cost</td><td class="ps-value"><?= esc($peso($v['at_cost'])) ?></td></tr>
                <tr><td>Value at selling price</td><td class="ps-value"><?= esc($peso($v['at_price'])) ?></td></tr>
                <tr class="ps-total ps-profit"><td>Difference (if everything sold at today's prices)</td><td class="ps-value"><?= esc($peso($v['difference'])) ?></td></tr>
            </tbody></table>
            <div class="ps-note"><?= esc(AccountingReports::inventoryCounts($v)) ?></div>
        </div>

        <h2>By category</h2>
        <?php $head = '<thead><tr><th>Category</th><th class="num">Pieces in stock</th><th class="num">Value at cost (₱)</th><th class="num">Value at selling price (₱)</th></tr></thead>'; ?>
        <table>
            <?= $head ?>
            <tbody>
                <?php if ($v['categories'] === []): ?><tr><td colspan="4">Nothing is in stock.</td></tr><?php endif; ?>
                <?php foreach ($v['categories'] as $c): ?>
                    <tr>
                        <td><?= esc($c['category']) ?></td>
                        <td class="num"><?= number_format($c['pieces']) ?></td>
                        <td class="num"><?= $num($c['at_cost']) ?></td>
                        <td class="num"><?= $num($c['at_price']) ?></td>
                    </tr>
                    <?php if (++$n % 40 === 0): ?><?= $newPage($head) ?><?php endif; ?>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td>Total</td>
                    <td class="num"><?= number_format($v['pieces']) ?></td>
                    <td class="num"><?= $num($v['at_cost']) ?></td>
                    <td class="num"><?= $num($v['at_price']) ?></td>
                </tr>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="foot"><?= $type === 'inventory' ? "Figures are taken from the products' current stock, unit cost and selling price; archived items are not counted." : "Figures are taken from the system's receipts and received stock orders." ?></div>
</body>
</html>
