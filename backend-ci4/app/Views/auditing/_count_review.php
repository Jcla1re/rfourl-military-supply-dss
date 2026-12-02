<?php
/**
 * Auditing > Stock Count > one submitted count: the differences, the reasons, the owner's review.
 * @var string $base   'admin' | 'staff'
 * @var bool   $owner  the owner is looking (peso amounts at cost; approve / reject)
 * @var bool   $mine   the viewer counted it (adds the reasons)
 * @var array  $count
 * @var list<array> $lines   StockCount::lines()
 * @var array{pcs: int, php: float} $totals
 * @var array{total: int, types: array<string, int>} $movements  since the count was submitted
 */
use App\Libraries\OnceToken;
use App\Libraries\StockCount;
use App\Models\InventoryLogModel;
use App\Models\ProductModel;

$id       = (int) $count['count_id'];
$status   = $count['status'];
$addReasons = $status === StockCount::REASONS && $mine;
$review   = $owner && $status === StockCount::PENDING;
$canReject = $owner && in_array($status, [StockCount::PENDING, StockCount::REASONS], true);
$cols     = $owner ? 6 : 5;
$ago      = static function (?string $when): string {
    $days = $when === null ? 0 : (int) floor((strtotime(date('Y-m-d')) - strtotime(substr($when, 0, 10))) / 86400);

    return $days <= 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago');
};
$money = static fn (float $n): string => StockCount::signed(round($n, 2), 2);
$when  = $count['submitted_at'] ?? $count['started_at'];

// "N of M reasons missing" next to Send to owner / Apply count (kept live by the script below).
$needed  = 0;
$missing = 0;
foreach ($lines as $l) {
    if (StockCount::variance($l) !== 0) {
        $needed++;
        $missing += trim((string) $l['reason']) === '' ? 1 : 0;
    }
}
$missingText = static fn (int $n, int $of): string => $n . ' of ' . $of . ' ' . ($of === 1 ? 'reason' : 'reasons') . ' missing';

// "e.g. Army Bonnet: stock 3 now → 1 after approval" (the first line with a difference)
$example = null;
foreach ($lines as $l) {
    if (StockCount::variance($l) !== 0) {
        $now     = (int) $l['current_stock'];
        $example = ProductModel::nameWithSize($l) . ': stock ' . $now . ' now → ' . ($now + StockCount::variance($l)) . ' after approval';
        break;
    }
}
// Reject dialog: "e.g. Recount the back shelf; Bath Towel looks too low" (the biggest peso difference).
$rejectExample = 'e.g. Recount the back shelf';
$biggest       = 0.0;
foreach ($lines as $l) {
    $v = StockCount::variance($l);
    if ($v !== 0 && abs($v * (float) $l['unit_cost']) >= $biggest) {
        $biggest       = abs($v * (float) $l['unit_cost']);
        $rejectExample = 'e.g. Recount the back shelf; ' . str_replace(' · Size ', ' · ', ProductModel::nameWithSize($l)) . ' looks too ' . ($v < 0 ? 'low' : 'high');
    }
}
$counter = (string) ($count['counted_by_name'] ?? 'The staff member');

$types = [];
foreach ($movements['types'] as $t => $n) {
    $types[] = mb_strtolower(InventoryLogModel::LABELS[$t] ?? $t) . ($n === 1 ? '' : 's');
}

$subtitle = match (true) {
    $addReasons && $owner => 'The counts are fixed. Add a reason for each difference, then apply the count: stock changes by each difference.',
    $addReasons           => 'The counts are fixed. Add a reason for each difference, then send it to the owner.',
    $review               => 'Approving changes stock by each variance. Sales since the count are kept.',
    $status === StockCount::PENDING  => 'Waiting for the owner to approve or reject the differences.',
    $status === StockCount::REASONS  => 'Waiting for ' . ($count['counted_by_name'] ?? 'the counter') . ' to add the reasons.',
    $status === StockCount::APPROVED => 'Approved by ' . ($count['reviewed_by_name'] ?? 'the owner') . ' on ' . date('M j, Y g:i A', strtotime((string) $count['reviewed_at'])) . '. Stock was changed by each difference.',
    $status === StockCount::APPLIED  => 'Applied on ' . date('M j, Y g:i A', strtotime((string) ($count['reviewed_at'] ?? $when))) . '. Stock was changed by each difference.',
    $status === StockCount::REJECTED => 'Rejected by ' . ($count['reviewed_by_name'] ?? 'the owner') . ' on ' . date('M j, Y g:i A', strtotime((string) $count['reviewed_at'])) . '. Stock was not changed.',
    default => '',
};
?>
<div class="au-panel" id="countReview" data-status="<?= esc($status, 'attr') ?>">
    <div class="au-head">
        <div>
            <p class="au-title"><strong>Count #<?= $id ?></strong> · <?= esc(StockCount::covers($count, count($lines))) ?> · counted by <?= esc($count['counted_by_name'] ?? '—') ?> · <?= esc(date('M j, Y g:i A', strtotime((string) $when))) ?>
                <span class="au-badge s-<?= esc(explode(' ', $status)[0], 'attr') ?>"><?= esc(StockCount::LABELS[$status] ?? $status) ?></span></p>
            <p class="au-sub"><?= esc($subtitle) ?></p>
        </div>
    </div>

    <?php if ($status === StockCount::REJECTED && ! empty($count['review_note'])): ?>
        <div class="au-bad" id="rejectNote">Owner's note: "<?= esc($count['review_note']) ?>". Start a recount if needed.</div>
    <?php endif; ?>

    <?php if (in_array($status, [StockCount::PENDING, StockCount::REASONS], true) && $movements['total'] > 0): ?>
        <div class="au-blind" id="movementsSince"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>
            <span><strong><?= (int) $movements['total'] ?> stock <?= $movements['total'] === 1 ? 'movement' : 'movements' ?> since this count</strong> (<?= esc(implode(', ', $types)) ?>, <?= esc($ago($when)) ?>).
            Variances are applied as changes<?= $example !== null ? ', e.g. ' . esc($example) : '' ?>.</span></div>
    <?php elseif ($review): ?>
        <div class="au-blind" id="movementsSince"><i class="bi bi-check2-circle" aria-hidden="true"></i><span>No stock movements since this count (<?= esc($ago($when)) ?>). Variances are applied as changes.</span></div>
    <?php endif; ?>

    <?php if ($addReasons): ?>
        <div class="au-bad" id="signedOutNote" role="alert" hidden>You were signed out. <a href="<?= esc(site_url('login') . '?return=' . rawurlencode('/' . $base . '/auditing/count/' . $id . '/review'), 'attr') ?>">Sign in again.</a> Your typed reasons are still on this page.</div>
    <?php endif; ?>

    <form method="post" action="<?= site_url($base . '/auditing/count/' . $id . '/reasons') ?>" id="reasonsForm" data-submit-once data-busy-label="Sending…"<?php if ($addReasons): ?>
          data-autosave-url="<?= esc(site_url($base . '/auditing/count/' . $id . '/reason'), 'attr') ?>"<?php endif; ?>>
        <?= csrf_field() ?>
        <?= OnceToken::field('stock_count_reasons') ?>
        <div class="data-table-wrap">
            <table class="data-table au-table" id="countDiff">
                <thead>
                    <tr><th>Item</th><th class="num">Expected</th><th class="num">Counted</th><th class="num">Variance (pcs)</th><?php if ($owner): ?><th class="num">Variance (₱)</th><?php endif; ?><th>Reason</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($lines as $l): ?>
                        <?php $v = StockCount::variance($l); ?>
                        <tr class="au-diff-row" data-item="<?= esc($l['item_id'], 'attr') ?>">
                            <td><?= esc(str_replace(' · Size ', ' · ', ProductModel::nameWithSize($l))) ?></td>
                            <td class="num"><?= (int) $l['expected_qty'] ?></td>
                            <td class="num"><?= (int) $l['counted_qty'] ?></td>
                            <td class="num"><?= esc(StockCount::signed($v)) ?></td>
                            <?php if ($owner): ?><td class="num"><?= esc($money($v * (float) $l['unit_cost'])) ?></td><?php endif; ?>
                            <td>
                                <?php if ($addReasons && $v !== 0): ?>
                                    <label class="visually-hidden" for="r-<?= (int) $l['line_id'] ?>">Reason, <?= esc($l['item_name']) ?></label>
                                    <input type="text" maxlength="<?= StockCount::MAX_REASON ?>" class="au-reason-input<?= trim((string) $l['reason']) === '' ? ' missing' : '' ?>" id="r-<?= (int) $l['line_id'] ?>"
                                           name="reason[<?= (int) $l['line_id'] ?>]" value="<?= esc((string) ($l['reason'] ?? ''), 'attr') ?>" placeholder="Why is it different?" required
                                           autocomplete="off" data-line="<?= (int) $l['line_id'] ?>" data-saved="<?= esc((string) ($l['reason'] ?? ''), 'attr') ?>" aria-describedby="rs-<?= (int) $l['line_id'] ?>">
                                    <span class="au-save-state" id="rs-<?= (int) $l['line_id'] ?>" aria-live="polite"></span>
                                <?php else: ?>
                                    <?= esc(trim((string) $l['reason']) !== '' ? $l['reason'] : '—') ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="au-total" id="countTotal">
                        <td colspan="3">Total variance</td>
                        <td class="num"><?= esc(StockCount::signed($totals['pcs'])) ?></td>
                        <?php if ($owner): ?><td class="num"><?= esc($money($totals['php'])) ?></td><?php endif; ?>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php if ($addReasons): ?>
            <div class="au-actions">
                <span class="au-progress">The counted numbers can't be changed. Wrong number? Ask the owner to reject the count, then recount.</span>
                <span class="au-missing" id="reasonsMissing" data-needed="<?= $needed ?>" aria-live="polite"<?= $missing === 0 ? ' hidden' : '' ?>><?= esc($missingText($missing, $needed)) ?></span>
                <button type="submit" class="btn btn-success au-btn" id="sendReasons"<?= $missing > 0 ? ' disabled' : '' ?>><?= $owner ? 'Apply count' : 'Send to owner' ?></button>
            </div>
        <?php endif; ?>
    </form>

    <?php if ($canReject && ! $addReasons): ?>
        <div class="au-actions">
            <button type="button" class="btn au-btn au-btn-danger" id="rejectCount" aria-haspopup="dialog">Reject…</button>
            <?php if ($review): ?>
                <form method="post" action="<?= site_url('admin/auditing/count/' . $id . '/approve') ?>" id="approveForm" class="d-inline" data-submit-once data-confirm="Stock changes by each difference. Sales since the count are kept." data-confirm-title="Approve and update stock?" data-confirm-ok="Approve" data-confirm-variant="success">
                    <?= csrf_field() ?>
                    <?= OnceToken::field('stock_count_approve') ?>
                    <button type="submit" class="btn btn-success au-btn" id="approveCount">Approve and update stock</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($canReject && ! $addReasons): ?>
        <?php // The Reject dialog (RejectCountV1). Without JavaScript the form still posts normally. ?>
        <div class="modal fade confirm-modal au-reject-modal" id="rejectModal" tabindex="-1" aria-labelledby="rejectModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" action="<?= site_url('admin/auditing/count/' . $id . '/reject') ?>" id="rejectForm" novalidate>
                    <?= csrf_field() ?>
                    <?= OnceToken::field('stock_count_reject') ?>
                    <div class="modal-body">
                        <div class="confirm-icon danger" aria-hidden="true"><i class="bi bi-exclamation-triangle"></i></div>
                        <h5 class="confirm-title" id="rejectModalTitle">Reject count #<?= $id ?>?</h5>
                        <p class="confirm-message">Stock won't change. <?= esc($counter) ?> can count these items again.</p>
                        <label for="rejectNoteInput" class="au-dlg-label">Why are you rejecting it?</label>
                        <textarea class="au-text au-dlg-note" id="rejectNoteInput" name="note" rows="3" maxlength="255" required aria-describedby="rejectNoteHint rejectError"
                                  placeholder="<?= esc($rejectExample, 'attr') ?>"></textarea>
                        <p class="au-dlg-hint" id="rejectNoteHint">Required. The staff will see this note.</p>
                        <div class="au-bad au-dlg-error" id="rejectError" role="alert" hidden></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" id="rejectCancel" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-maroon" id="rejectSubmit" disabled>Reject count</button>
                    </div>
                </form>
            </div>
        </div>
<?php endif; ?>
<?php if ($addReasons || ($canReject && ! $addReasons)): ?><?= view('auditing/_post_json') ?><?php endif; ?>
<script>
(() => {
    // The Reject dialog. "Reject count" stays disabled until there is a note (the server refuses an
    // empty one too). Never stuck: while sending it says "Rejecting…"; on success the page goes to the
    // list (the toast is waiting there); on any error the dialog stays open with the message, the note
    // is kept and the button works again. Cancel / Esc close it and keep nothing.
    const rejectModalEl = document.getElementById('rejectModal');
    if (rejectModalEl && window.bootstrap && window.AuPost) {
        document.body.appendChild(rejectModalEl); // above the page's own stacking (like the shared dialog)
        const dlg = bootstrap.Modal.getOrCreateInstance(rejectModalEl);
        const rForm = document.getElementById('rejectForm');
        const note = document.getElementById('rejectNoteInput');
        const ok = document.getElementById('rejectSubmit');
        const cancel = document.getElementById('rejectCancel');
        const err = document.getElementById('rejectError');
        const idle = ok.textContent;
        let busy = false;
        const syncOk = () => { ok.disabled = busy || note.value.trim() === ''; };
        const showError = (html) => { err.innerHTML = html; err.hidden = false; };
        const text = (t) => String(t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const setBusy = (on) => {
            busy = on;
            ok.textContent = on ? 'Rejecting…' : idle;
            cancel.disabled = on;
            note.readOnly = on;
            syncOk();
        };

        document.getElementById('rejectCount').addEventListener('click', () => dlg.show());
        note.addEventListener('input', () => { syncOk(); if (!err.hidden) { err.hidden = true; } });
        rejectModalEl.addEventListener('shown.bs.modal', () => note.focus());
        rejectModalEl.addEventListener('hide.bs.modal', (e) => { if (busy) { e.preventDefault(); } }); // never closed mid-send
        rejectModalEl.addEventListener('hidden.bs.modal', () => { note.value = ''; err.hidden = true; err.textContent = ''; syncOk(); });

        rForm.addEventListener('submit', (e) => {
            e.preventDefault();
            if (busy || note.value.trim() === '') { syncOk(); return; }
            err.hidden = true;
            setBusy(true);
            const fields = { note: note.value };
            const key = rForm.querySelector('input[name="<?= OnceToken::FIELD ?>"]');
            if (key) { fields['<?= OnceToken::FIELD ?>'] = key.value; }
            AuPost.post(rForm.action, fields).then(({ status, data, signedOut: out, network }) => {
                if (status === 200 && data && data.ok === true) {
                    busy = false;
                    dlg.hide();
                    window.location.href = data.redirect;
                    return;
                }
                setBusy(false);
                if (out) {
                    showError('You were signed out. <a href="' + text((window.APP_SESSION && window.APP_SESSION.loginUrl) || '/login') + '?return=' + encodeURIComponent(location.pathname) + '" target="_blank" rel="noopener">Sign in again</a>, then press Reject count again. Your note is still here.');
                } else if (network) {
                    showError("Couldn't reach the server. Check the connection, then press Reject count again.");
                } else {
                    showError(text((data && data.error) || "Couldn't reject the count. Please try again."));
                }
                note.focus();
            });
        });
        syncOk();
    }


    // Auto-save, one reason at a time (blur, or ~1 s after typing stops). "Saved ✓" only when the
    // server answered 200 {saved: true} and the box still holds what was sent. No one-time key:
    // Send's submission_key is never sent here. Send stays disabled until every reason is there and
    // while signed out; the server checks again.
    const form = document.getElementById('reasonsForm');
    const send = document.getElementById('sendReasons');
    const left = document.getElementById('reasonsMissing');
    if (!form || !send || !left) { return; }
    const boxes = [...form.querySelectorAll('.au-reason-input')];
    const needed = boxes.length;
    const url = form.dataset.autosaveUrl;
    const signedOutNote = document.getElementById('signedOutNote');
    const clean = (v) => v.replace(/\s+/g, ' ').trim().slice(0, <?= StockCount::MAX_REASON ?>);
    const state = new Map(boxes.map((b) => [b, { timer: null, inFlight: null }]));
    let sending = false;
    let signedOut = false;
    let stopped = false; // the count is no longer "Reasons needed" (409): nothing more can be saved

    const sync = () => {
        const missing = boxes.filter((b) => b.value.trim() === '').length;
        boxes.forEach((b) => b.classList.toggle('missing', b.value.trim() === ''));
        left.textContent = missing + ' of ' + needed + ' ' + (needed === 1 ? 'reason' : 'reasons') + ' missing';
        left.hidden = missing === 0;
        send.disabled = missing > 0 || signedOut || stopped;
    };
    const show = (box, text, kind) => {
        const el = document.getElementById(box.getAttribute('aria-describedby'));
        el.textContent = text;
        el.className = 'au-save-state' + (kind ? ' ' + kind : '');
    };
    const unsaved = (box) => clean(box.value) !== box.dataset.saved;

    const markSignedOut = () => {
        signedOut = true;
        signedOutNote.hidden = false;
        boxes.forEach((b) => { if (unsaved(b)) { show(b, 'Not saved', 'bad'); } });
        sync();
    };

    const save = (box) => {
        const st = state.get(box);
        clearTimeout(st.timer);
        if (sending || signedOut || stopped || st.inFlight !== null || !unsaved(box)) { return; }
        const text = clean(box.value);
        st.inFlight = text;
        show(box, 'Saving…', '');
        AuPost.post(url, { line_id: box.dataset.line, reason: text }, { keepalive: true }).then(({ status, data, signedOut: out, network }) => {
            st.inFlight = null;
            if (status === 200 && data && data.saved === true) {
                box.dataset.saved = data.reason;
                if (clean(box.value) === data.reason) { show(box, 'Saved ✓', 'ok'); } else { save(box); }
                return;
            }
            if (out) {
                markSignedOut();
                return;
            }
            if (status === 409) {
                stopped = true;
                boxes.forEach((b) => { b.readOnly = true; });
                show(box, (data && data.error) || 'Already sent. The reasons can no longer be changed.', 'bad');
                sync();
                return;
            }
            show(box, network ? "Couldn't save. Check the connection; it tries again when you type." : "Couldn't save. " + ((data && data.error) || 'Please try again.'), 'bad');
        });
    };

    boxes.forEach((box) => {
        box.addEventListener('input', () => {
            sync();
            const st = state.get(box);
            clearTimeout(st.timer);
            if (signedOut || stopped) { return; }
            if (unsaved(box)) { show(box, '', ''); } else { show(box, 'Saved ✓', 'ok'); }
            st.timer = setTimeout(() => save(box), 1000);
        });
        box.addEventListener('blur', () => save(box));
    });

    // Send: no more auto-saves (the form carries every reason itself).
    form.addEventListener('submit', () => {
        sending = true;
        state.forEach((st) => clearTimeout(st.timer));
    });

    // "Leave page?" only for a reason typed and not saved (a save already on its way with the same
    // text still lands: keepalive). Never on Send, nor when the sign-out watcher takes the page away.
    let forcedLeave = false;
    window.addEventListener('session:leaving', () => { forcedLeave = true; });
    window.addEventListener('beforeunload', (e) => {
        if (sending || forcedLeave || stopped) { return; }
        if (boxes.some((b) => unsaved(b) && state.get(b).inFlight !== clean(b.value))) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
    // Shown again from the back/forward cache: reload, so the boxes show what the server has.
    window.addEventListener('pageshow', (e) => { if (e.persisted) { location.reload(); } });

    sync();
})();
</script>
