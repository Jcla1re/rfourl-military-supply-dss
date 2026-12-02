<?php
/**
 * Auditing > Cash Count (End-of-day cash count). From AuditingActions::cashData():
 * @var string $base  'admin' | 'staff'
 * @var bool   $owner
 * @var array  $cash  App\Libraries\CashCount::current()
 * @var list<array> $history
 * @var float  $float      opening-float setting
 * @var float  $threshold  alert setting
 */
use App\Libraries\CashCount;
use App\Libraries\OnceToken;

$peso   = static fn (float $n): string => '₱' . number_format($n, 2);
$num    = static fn (float $n): string => number_format($n, 2);
$error  = session()->getFlashdata('cash_error');
$field  = session()->getFlashdata('cash_field');
$prevId = $cash['prev'] ? (int) $cash['prev']['cash_count_id'] : 0;
$left   = (string) (old('cash_left') ?? ''); // starts empty: it must be typed (the placeholder suggests the usual change money)
?>
<div class="au-cash" id="cashCount">
    <section class="au-panel" aria-labelledby="cashSummaryTitle" id="cashSummary">
        <p class="au-title" id="cashSummaryTitle"><strong>End-of-day cash count</strong> · <?= esc(date('M j, Y', strtotime($cash['now']))) ?></p>
        <p class="au-sub"><?= $cash['first']
            ? 'First count: from the start of today, with the opening float.'
            : 'Since the last count: ' . esc(date('M j, Y g:i A', strtotime($cash['since']))) ?></p>

        <div class="mt-2">
            <div class="au-row"><span><?= $cash['first'] ? 'Opening float' : 'Cash left in drawer at last count' ?></span><span class="v" id="cashStart"><?= $peso($cash['starting']) ?></span></div>
            <div class="au-row"><span>Cash sales (<?= (int) $cash['receipts'] ?> <?= $cash['receipts'] === 1 ? 'receipt' : 'receipts' ?>)</span><span class="v" id="cashSales"><?= $peso($cash['cash_sales']) ?></span></div>
            <div class="au-row au-strong"><span>Expected in drawer</span><span class="v" id="cashExpected"><?= $peso($cash['expected']) ?></span></div>
        </div>

        <p class="au-label">GCash to check in the GCash app · <?= $peso($cash['gcash_total']) ?></p>
        <?php if ($cash['gcash'] === []): ?>
            <p class="au-sub">No GCash payments since the last count.</p>
        <?php else: ?>
            <ul class="au-gcash" id="gcashList">
                <?php foreach ($cash['gcash'] as $i => $g): ?>
                    <li><label><input type="checkbox" class="form-check-input me-2"> <?= esc(trim(chunk_split($g['reference'], 4, ' '))) ?> · <?= $peso($g['amount']) ?> · #<?= esc($g['receipt_no']) ?></label></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($cash['refunds'] !== []): ?>
            <?php $refs = array_filter(array_column($cash['refunds'], 'receipt_no')); $n = count($cash['refunds']); ?>
            <div class="au-warn" id="refundWarning"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                <?= $n ?> <?= $n === 1 ? 'return' : 'returns' ?> marked <strong>Refund issued</strong> since the last count<?= $refs !== [] ? ' (#' . esc(implode(', #', $refs)) . ')' : '' ?>.
                If cash was given back, the drawer will look short by that amount.</div>
        <?php endif; ?>

        <?php if ($cash['cashiers'] !== []): ?>
            <p class="au-label">By cashier (for reference)</p>
            <?php foreach ($cash['cashiers'] as $c): ?>
                <div class="au-row"><span><?= esc($c['name']) ?> · <?= (int) $c['receipts'] ?> <?= $c['receipts'] === 1 ? 'receipt' : 'receipts' ?></span><span class="v"><?= $peso((float) $c['cash']) ?></span></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="au-panel" aria-labelledby="drawerTitle">
        <p class="au-title" id="drawerTitle"><strong>Count the drawer</strong></p>
        <p class="au-sub">Enter how many of each note. Coins as one total.</p>
        <?php if ($error): ?><div class="au-bad" id="cashError" role="alert"><?= esc($error) ?></div><?php endif; ?>

        <form method="post" action="<?= site_url($base . '/auditing/cash') ?>" id="cashForm" autocomplete="off" data-submit-once data-busy-label="Saving…" data-confirm="Saved counts can't be changed. A correction is a new count with a note." data-confirm-title="Save this cash count?" data-confirm-ok="Save count" data-confirm-variant="success">
            <?= csrf_field() ?>
            <?= OnceToken::field('cash_count') ?>
            <input type="hidden" name="prev_id" value="<?= $prevId ?>">
            <input type="hidden" name="expected" value="<?= esc(number_format($cash['expected'], 2, '.', ''), 'attr') ?>" id="expectedValue">
            <?php foreach (CashCount::DENOMINATIONS as $d): ?>
                <div class="au-denom">
                    <label for="qty<?= $d ?>">₱<?= number_format($d) ?></label>
                    <input type="text" inputmode="numeric" maxlength="6" id="qty<?= $d ?>" name="qty_<?= $d ?>" data-value="<?= $d ?>" class="au-qty" value="<?= esc((string) old('qty_' . $d, ''), 'attr') ?>" placeholder="0">
                    <span class="sub" id="sub<?= $d ?>">—</span>
                </div>
            <?php endforeach; ?>
            <div class="au-denom">
                <label for="coins">Coins</label>
                <span class="au-muted" style="font-size:12px">total in pesos</span>
                <input type="text" inputmode="decimal" id="coins" name="coins" value="<?= esc((string) old('coins', ''), 'attr') ?>" placeholder="0.00">
            </div>
            <div class="au-row au-strong"><span>Counted</span><span class="v" id="countedTotal">—</span></div>
            <div class="au-diff" id="diffBox"><span>Difference</span><strong id="diffText">—</strong></div>

            <div class="mb-3">
                <label for="cashLeft" class="au-title d-block mb-1"><strong>Cash left in drawer</strong></label>
                <input type="text" inputmode="decimal" class="au-text" id="cashLeft" name="cash_left" value="<?= esc($left, 'attr') ?>" placeholder="e.g. <?= esc(number_format($float, 0), 'attr') ?> (usual change money)" required aria-describedby="cashLeftHint">
                <div class="au-sub" id="cashLeftHint">Change money kept for the next count. <span id="removedText">Removed from drawer: — · next count starts from: —</span></div>
                <div class="au-field-error" id="cashLeftError" hidden>Cash left can't be more than the counted total.</div>
                <?php if ($field === 'cash_left'): ?><div class="au-field-error"><?= esc($error) ?></div><?php endif; ?>
            </div>
            <div class="mb-3" id="noteBox">
                <label for="cashNote" class="au-title d-block mb-1"><strong>Note</strong> <span id="noteRequired" class="au-muted">(required when the count is not exact)</span></label>
                <textarea class="au-text" id="cashNote" name="note" rows="2" maxlength="255" placeholder="e.g. ₱100 used for delivery fee"><?= esc((string) old('note', '')) ?></textarea>
            </div>
            <?php if ($history !== []): ?>
                <div class="mb-3">
                    <label for="correctsId" class="au-title d-block mb-1">Correcting an earlier count? <span class="au-muted">(optional)</span></label>
                    <select class="au-text" id="correctsId" name="corrects_id">
                        <option value="">No</option>
                        <?php foreach (array_slice($history, 0, 10) as $h): ?>
                            <option value="<?= (int) $h['cash_count_id'] ?>">#<?= (int) $h['cash_count_id'] ?> · <?= esc(date('M j, g:i A', strtotime($h['counted_at']))) ?> · <?= esc(CashCount::differenceText((float) $h['difference'])) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="au-actions">
                <span class="au-progress">Saved counts can't be changed.</span>
                <button type="submit" class="btn btn-success au-btn" id="saveCash" disabled>Save count</button>
            </div>
        </form>
    </section>
</div>

<div class="au-panel" id="cashHistory">
    <p class="au-title"><strong><?= $owner ? 'Saved cash counts' : 'Your saved cash counts' ?></strong></p>
    <p class="au-sub">Final once saved. A correction is a new count with a note.</p>
    <div class="data-table-wrap mt-2">
        <table class="data-table au-table">
            <thead><tr><th>Count</th><th>Counted</th><th>By</th><th class="num">Expected (₱)</th><th class="num">Counted (₱)</th><th class="num">Difference (₱)</th><th class="num">Left in drawer (₱)</th><th class="num">GCash (₱)</th><th>Note</th></tr></thead>
            <tbody>
                <?php if ($history === []): ?>
                    <tr><td colspan="9" class="text-center py-4 au-muted">No cash counts yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($history as $h): ?>
                    <?php $d = (float) $h['difference']; ?>
                    <tr>
                        <td>#<?= (int) $h['cash_count_id'] ?></td>
                        <td><?= esc(date('M j, Y g:i A', strtotime($h['counted_at']))) ?></td>
                        <td><?= esc($h['full_name'] ?? '—') ?></td>
                        <td class="num"><?= $num((float) $h['expected_cash']) ?></td>
                        <td class="num"><?= $num((float) $h['counted_cash']) ?></td>
                        <td class="num<?= $d < 0 ? ' text-danger' : '' ?>"><?= $d == 0.0 ? 'Exact' : esc(($d > 0 ? '+' : '-') . $num(abs($d))) ?></td>
                        <td class="num"><?= $num((float) $h['cash_left']) ?></td>
                        <td class="num"><?= $num((float) $h['gcash_total']) ?></td>
                        <td><?= esc(trim(($h['note'] ?? '') . (! empty($h['corrects_id']) ? ' (corrects #' . (int) $h['corrects_id'] . ')' : '')) ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($owner): ?>
    <div class="au-panel" id="cashSettings">
        <p class="au-title"><strong>Cash count settings</strong></p>
        <p class="au-sub">The opening float is the expected cash for the very first count. You are alerted when a count is off by more than the alert amount.</p>
        <form method="post" action="<?= site_url('admin/auditing/settings') ?>" class="au-settings mt-2" data-submit-once>
            <?= csrf_field() ?>
            <div><label for="openingFloat">Opening float (₱)</label><input type="text" inputmode="decimal" id="openingFloat" name="opening_float" value="<?= esc(number_format($float, 2, '.', ''), 'attr') ?>"></div>
            <div><label for="alertThreshold">Alert when off by more than (₱)</label><input type="text" inputmode="decimal" id="alertThreshold" name="alert_threshold" value="<?= esc(number_format($threshold, 2, '.', ''), 'attr') ?>"></div>
            <button type="submit" class="btn au-btn au-btn-light">Save settings</button>
        </form>
    </div>
<?php endif; ?>

<script>
(() => {
    const expected = parseFloat(document.getElementById('expectedValue').value) || 0;
    const qty = Array.from(document.querySelectorAll('.au-qty'));
    const coins = document.getElementById('coins');
    const left = document.getElementById('cashLeft');
    const note = document.getElementById('cashNote');
    const save = document.getElementById('saveCash');
    const box = document.getElementById('diffBox');
    const money = (v) => { const n = parseFloat(String(v).replace(/[, ]/g, '')); return Number.isFinite(n) && n >= 0 ? n : 0; };
    const fmt = (n) => '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const update = () => {
        let total = money(coins.value);
        let typed = coins.value.trim() !== '';
        qty.forEach((q) => {
            q.value = q.value.replace(/[^0-9]/g, '');
            const n = parseInt(q.value || '0', 10);
            const sub = document.getElementById('sub' + q.dataset.value);
            sub.textContent = n > 0 ? fmt(n * parseInt(q.dataset.value, 10)) : '—';
            total += n * parseInt(q.dataset.value, 10);
            typed = typed || q.value !== '';
        });
        total = Math.round(total * 100) / 100;
        document.getElementById('countedTotal').textContent = typed ? fmt(total) : '—';
        const diff = Math.round((total - expected) * 100) / 100;
        const text = document.getElementById('diffText');
        box.classList.remove('short', 'over', 'exact');
        if (!typed) { text.textContent = '—'; } else if (diff === 0) { text.textContent = 'Exact'; box.classList.add('exact'); }
        else if (diff < 0) { text.textContent = 'Short by ' + fmt(-diff); box.classList.add('short'); }
        else { text.textContent = 'Over by ' + fmt(diff); box.classList.add('over'); }
        const leftTyped = left.value.trim() !== '';
        const keep = money(left.value);
        const tooMuch = typed && leftTyped && keep > total;
        document.getElementById('cashLeftError').hidden = !tooMuch;
        document.getElementById('removedText').textContent = typed && leftTyped && !tooMuch
            ? 'Removed from drawer: ' + fmt(total - keep) + ' · next count starts from: ' + fmt(keep)
            : 'Removed from drawer: — · next count starts from: —';
        const needNote = typed && diff !== 0;
        note.required = needNote;
        document.getElementById('noteRequired').textContent = needNote ? '(required: the count is not exact)' : '(required when the count is not exact)';
        save.disabled = !typed || !leftTyped || tooMuch || (needNote && note.value.trim() === '');
    };
    [...qty, coins, left, note].forEach((el) => el.addEventListener('input', update));
    update();
})();
</script>
