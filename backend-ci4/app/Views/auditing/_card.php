<?php
/**
 * Auditing > Stock Card. From AuditingActions::cardData():
 * @var string     $base     'admin' | 'staff'
 * @var string     $from     Y-m-d
 * @var string     $to       Y-m-d
 * @var string     $itemId   the item shown ('' = none picked)
 * @var array|null $card     App\Libraries\StockCard::build()
 * @var bool       $notFound an item was asked for that does not exist
 * @var list<array{item_id: string, label: string}> $items
 * @var string|null $goLive  first inventory_log date
 */
use App\Libraries\AccountingReports;
use App\Libraries\StockCard;

$page    = site_url($base === 'admin' ? 'admin/auditing' : 'staff/auditing/stock-card');
$keep    = ($base === 'admin' ? ['tab' => 'card'] : []) + ($itemId !== '' ? ['item' => $itemId] : []);
$query   = http_build_query($keep + ['from' => $from, 'to' => $to]);
$exports = $card ? '<div class="rp-exports">'
    . '<a class="btn btn-outline-secondary rp-btn-secondary" href="' . site_url($base . '/auditing/card/pdf') . '?' . esc($query, 'attr') . '"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Export PDF</a>'
    . '<a class="btn btn-outline-secondary rp-btn-secondary" href="' . site_url($base . '/auditing/card/csv') . '?' . esc($query, 'attr') . '"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export CSV</a>'
    . '</div>' : '';
$current = '';
foreach ($items as $it) {
    if ($it['item_id'] === $itemId) {
        $current = $it['label'];
    }
}
$picker = '<div class="au-item"><label for="auItem">Item</label><div class="au-item-box"><i class="bi bi-search" aria-hidden="true"></i>'
    . '<input type="text" id="auItem" list="auItems" autocomplete="off" placeholder="Search name or size" value="' . esc($current, 'attr') . '" aria-describedby="auItemHelp"></div>'
    . '<datalist id="auItems">';
foreach ($items as $it) {
    $picker .= '<option value="' . esc($it['label'], 'attr') . '" data-id="' . esc($it['item_id'], 'attr') . '"></option>';
}
$picker .= '</datalist><span id="auItemHelp" class="visually-hidden">Type part of the name, then pick the item.</span></div>';
?>
<?= view('partials/_date_range', [
    'action'  => $page,
    'from'    => $from,
    'to'      => $to,
    'base'    => $keep,
    'hidden'  => $keep + ['item' => $itemId],
    'exports' => $exports,
    'before'  => $picker,
]) ?>
<script>
// Picking an item from the list shows its card at once (the form keeps the dates).
(() => {
    const box = document.getElementById('auItem');
    const form = document.getElementById('rpFilter');
    const pick = () => {
        const opt = Array.from(document.querySelectorAll('#auItems option')).find((o) => o.value === box.value);
        if (!opt) return;
        form.querySelector('input[name="item"]').value = opt.dataset.id;
        form.querySelectorAll('#rpCustom input[type=date]').forEach((d) => { d.required = false; });
        form.submit();
    };
    box.addEventListener('change', pick);
    box.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); pick(); } });
})();
</script>

<div class="au-panel" id="stockCard">
    <?php if ($notFound): ?>
        <div class="au-bad">That item was not found. Pick one from the list.</div>
    <?php endif; ?>
    <?php if (! $card): ?>
        <p class="au-title"><strong>Stock card</strong></p>
        <p class="au-sub">Pick an item to see every time its stock went in or out, with the running balance.</p>
        <?php if ($note = StockCard::goLiveNote($goLive)): ?><div class="au-note"><?= esc($note) ?></div><?php endif; ?>
    <?php else: ?>
        <div class="au-head">
            <div>
                <p class="au-title"><strong>Stock card · <?= esc(str_replace(' · Size ', ', Size ', $card['item_label'])) ?></strong> · <?= esc(AccountingReports::periodText($from, $to)) ?></p>
                <p class="au-sub">Every time this item's stock went in or out, with the running balance.</p>
            </div>
        </div>
        <?php if ($card['log_mismatch']): ?>
            <div class="au-bad" id="cardMismatch"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= esc(StockCard::checkText($card)) ?></div>
        <?php endif; ?>
        <div class="data-table-wrap">
            <table class="data-table au-table" id="cardTable">
                <thead>
                    <tr><th>Date &amp; time</th><th>Type</th><th>Reference</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th><th>By</th><th>Note</th></tr>
                </thead>
                <tbody>
                    <tr class="au-forward" id="cardForward"><td colspan="5"><?= esc($card['forward_label']) ?></td><td class="num"><?= number_format($card['forward']) ?></td><td colspan="2"></td></tr>
                    <?php if ($card['rows'] === []): ?>
                        <tr><td colspan="8" class="text-center py-3 au-muted">No stock movements in this period.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($card['rows'] as $r): ?>
                        <tr class="au-move">
                            <td><?= esc(date('M j, Y g:i A', strtotime($r['when']))) ?></td>
                            <td><span class="au-badge t-<?= esc($r['type'], 'attr') ?>"><?= esc($r['label']) ?></span></td>
                            <td><?= esc($r['reference']) ?></td>
                            <td class="num"><?= $r['in'] !== null ? number_format($r['in']) : '—' ?></td>
                            <td class="num"><?= $r['out'] !== null ? number_format($r['out']) : '—' ?></td>
                            <td class="num"><?= number_format($r['balance']) ?></td>
                            <td><?= esc($r['by'] !== '' ? $r['by'] : '—') ?></td>
                            <td><?= esc($r['note']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="au-total" id="cardTotal">
                        <td colspan="3">Brought forward <?= number_format($card['forward']) ?> · In <?= number_format($card['in']) ?> · Out <?= number_format($card['out']) ?></td>
                        <td class="num"><?= number_format($card['in']) ?></td>
                        <td class="num"><?= number_format($card['out']) ?></td>
                        <td class="num"><?= number_format($card['closing']) ?></td>
                        <td colspan="2" id="cardCheck">
                            <?php if ($card['matches'] === true && ! $card['log_mismatch']): ?>
                                <span class="au-ok">Closing balance = current stock ✓</span>
                            <?php elseif ($card['matches'] === false || $card['log_mismatch']): ?>
                                <span class="text-danger">Closing balance · <?= esc(StockCard::checkText($card)) ?></span>
                            <?php else: ?>
                                Closing balance <span class="au-muted">· <?= esc(StockCard::checkText($card)) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php if ($note = StockCard::goLiveNote($card['go_live'])): ?><div class="au-note" id="goLiveNote"><?= esc($note) ?></div><?php endif; ?>
    <?php endif; ?>
</div>
