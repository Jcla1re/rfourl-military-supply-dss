<?php
/**
 * Stock card PDF (Auditing > Stock Card > Export PDF), same style as the Reports PDF.
 * Variables: $card (App\Libraries\StockCard::build()), $from, $to, $generatedAt.
 */
use App\Libraries\StockCard;

$periodText = date('F j, Y', strtotime($from)) . ($from === $to ? '' : ' to ' . date('F j, Y', strtotime($to)));
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1c1c1c; }
    h1 { font-size: 16px; margin: 0 0 2px; }
    .sub { color: #555; margin-bottom: 12px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #3d5230; color: #fff; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    .num { text-align: right; white-space: nowrap; }
    tr.forward td { background: #f7f6f2; font-weight: bold; }
    tr.total-row td { background: #e4efdf; font-weight: bold; font-size: 11px; }
    .warn { color: #8a1c1c; font-weight: bold; margin: 6px 0; }
    .foot { margin-top: 14px; color: #777; font-size: 9px; }
</style>
</head>
<body>
    <h1>Stock card · <?= esc($card['item_label']) ?> (#<?= esc($card['item']['item_id']) ?>)</h1>
    <div class="sub"><?= esc($periodText) ?> · Every time this item's stock went in or out, with the running balance.</div>
    <?php if ($card['log_mismatch']): ?><div class="warn"><?= esc(StockCard::checkText($card)) ?></div><?php endif; ?>
    <table>
        <thead>
            <tr><th>Date &amp; time</th><th>Type</th><th>Reference</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th><th>By</th><th>Note</th></tr>
        </thead>
        <tbody>
            <tr class="forward"><td colspan="5"><?= esc($card['forward_label']) ?></td><td class="num"><?= number_format($card['forward']) ?></td><td colspan="2"></td></tr>
            <?php if ($card['rows'] === []): ?>
                <tr><td colspan="8">No stock movements in this period.</td></tr>
            <?php endif; ?>
            <?php foreach ($card['rows'] as $r): ?>
                <tr>
                    <td><?= esc(date('M j, Y g:i A', strtotime($r['when']))) ?></td>
                    <td><?= esc($r['label']) ?></td>
                    <td><?= esc($r['reference']) ?></td>
                    <td class="num"><?= $r['in'] !== null ? number_format($r['in']) : '—' ?></td>
                    <td class="num"><?= $r['out'] !== null ? number_format($r['out']) : '—' ?></td>
                    <td class="num"><?= number_format($r['balance']) ?></td>
                    <td><?= esc($r['by'] !== '' ? $r['by'] : '—') ?></td>
                    <td><?= esc($r['note']) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td colspan="3">Brought forward <?= number_format($card['forward']) ?> · In <?= number_format($card['in']) ?> · Out <?= number_format($card['out']) ?></td>
                <td class="num"><?= number_format($card['in']) ?></td>
                <td class="num"><?= number_format($card['out']) ?></td>
                <td class="num"><?= number_format($card['closing']) ?></td>
                <td colspan="2"><?= $card['matches'] === true && ! $card['log_mismatch'] ? '' : 'Closing balance · ' ?><?= esc(StockCard::checkText($card)) ?></td>
            </tr>
        </tbody>
    </table>
    <?php if ($note = StockCard::goLiveNote($card['go_live'])): ?><div class="foot"><?= esc($note) ?></div><?php endif; ?>
    <div class="foot">Generated <?= esc($generatedAt) ?> · RfourL Military Supply</div>
</body>
</html>
