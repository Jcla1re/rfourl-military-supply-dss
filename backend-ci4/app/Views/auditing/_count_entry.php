<?php
/**
 * Auditing > Stock Count > counting a draft. BLIND: the system's numbers are never sent to this page
 * (StockCount::scopeItems() reads no stock), so the count is the counter's own.
 * @var string $base       'admin' | 'staff'
 * @var array  $count      the draft
 * @var list<array> $items items in its scope: item_id, item_name, size, category
 * @var array<string, int> $typed     counts saved so far (item_id => qty)
 * @var array<string, int> $elsewhere items in another open count (item_id => count no.)
 * @var list<string> $categories
 */
use App\Libraries\OnceToken;

$action  = site_url($base . '/auditing/count/' . (int) $count['count_id'] . '/save');
$scope   = $count['scope'];
$counted = count(array_filter($typed, static fn ($v) => $v !== null));
$saved   = $count['updated_at'] !== null && $count['updated_at'] !== $count['started_at'] ? date('g:i A', strtotime($count['updated_at'])) : '—';
?>
<div class="au-panel" id="countEntry">
    <div class="au-head">
        <div>
            <p class="au-title"><strong>New count</strong> · started <?= esc(date('M j, Y g:i A', strtotime($count['started_at']))) ?></p>
            <p class="au-sub">Count what is on the shelf. Leave a box empty if you didn't count that item.</p>
        </div>
        <form method="post" action="<?= site_url($base . '/auditing/count/' . (int) $count['count_id'] . '/cancel') ?>" data-confirm="The numbers typed so far are not kept." data-confirm-title="Cancel this count?" data-confirm-ok="Cancel count" data-confirm-variant="danger" data-submit-once>
            <?= csrf_field() ?>
            <?= OnceToken::field('stock_count_cancel') ?>
            <button type="submit" class="btn au-btn au-btn-light">Cancel</button>
        </form>
    </div>

    <form method="post" action="<?= esc($action, 'attr') ?>" id="countForm" autocomplete="off" data-submit-once data-busy-label="Saving…">
        <?= csrf_field() ?>
        <?= OnceToken::field('stock_count_save') ?>
        <div class="au-chips" role="group" aria-label="What to count">
            <button type="submit" name="do" value="scope:all" class="au-chip<?= $scope === 'all' ? ' on' : '' ?>"<?= $scope === 'all' ? ' aria-pressed="true"' : '' ?>>All items</button>
            <div class="dropdown d-inline-block">
                <button type="button" class="au-chip<?= $scope === 'category' ? ' on' : '' ?> dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"<?= $scope === 'category' ? ' aria-pressed="true"' : '' ?>>Category<?= $scope === 'category' ? ': ' . esc($count['category']) : '' ?></button>
                <ul class="dropdown-menu">
                    <?php foreach ($categories as $c): ?>
                        <li><button type="submit" name="do" value="scope:category:<?= esc($c, 'attr') ?>" class="dropdown-item"><?= esc($c) ?></button></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <button type="submit" name="do" value="scope:chosen" class="au-chip<?= $scope === 'chosen' ? ' on' : '' ?>"<?= $scope === 'chosen' ? ' aria-pressed="true"' : '' ?>>Chosen items</button>
        </div>

        <div class="au-blind" id="blindNotice"><i class="bi bi-eye-slash" aria-hidden="true"></i><span><strong>Blind count:</strong> the system's numbers are hidden while you count, so the count is your own. You'll see the differences after you submit.</span></div>

        <label for="auFind" class="visually-hidden">Find an item</label>
        <input type="search" id="auFind" class="au-search" placeholder="<?= $scope === 'chosen' ? 'Search for the items you counted' : 'Find an item' ?>">

        <div class="data-table-wrap">
            <table class="data-table au-table" id="countItems" data-scope="<?= esc($scope, 'attr') ?>">
                <thead><tr><th>Item</th><th>Size</th><th>Category</th><th class="num">Counted (pcs)</th></tr></thead>
                <tbody>
                    <?php if ($items === []): ?>
                        <tr><td colspan="4" class="text-center py-4 au-muted">No active items here.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($items as $it): ?>
                        <?php $id = (string) $it['item_id']; $value = $typed[$id] ?? null; $busy = $elsewhere[$id] ?? null; ?>
                        <tr class="au-count-item" data-category="<?= esc((string) ($it['category'] ?? ''), 'attr') ?>" data-name="<?= esc(mb_strtolower($it['item_name'] . ' ' . ($it['size'] ?? '') . ' ' . $id), 'attr') ?>"<?= $value !== null ? ' data-typed="1"' : '' ?>>
                            <td><?= esc($it['item_name']) ?></td>
                            <td><?= esc(($it['size'] ?? '') !== '' ? $it['size'] : '—') ?></td>
                            <td class="au-muted"><?= esc($it['category'] ?? '—') ?></td>
                            <td class="num">
                                <?php if ($busy !== null): ?>
                                    <span class="au-elsewhere">In count #<?= (int) $busy ?></span>
                                <?php else: ?>
                                    <label class="visually-hidden" for="c-<?= esc($id, 'attr') ?>">Counted, <?= esc($it['item_name']) ?></label>
                                    <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" class="au-count-input" id="c-<?= esc($id, 'attr') ?>" name="count[<?= esc($id, 'attr') ?>]" value="<?= $value !== null ? (int) $value : '' ?>" placeholder="—">
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="au-actions">
            <span class="au-progress" id="countProgress"><span id="countDone"><?= $counted ?></span> of <?= count($items) ?> counted · draft saved <?= esc($saved) ?></span>
            <button type="submit" name="do" value="draft" class="btn au-btn au-btn-light" id="saveDraft">Save draft</button>
            <button type="submit" name="do" value="submit" class="btn btn-success au-btn" id="submitCount"<?= $counted === 0 ? ' disabled' : '' ?>>Submit count</button>
        </div>
    </form>
</div>
<script>
(() => {
    // A page brought back from the browser's cache (Back after submitting) is reloaded, so the
    // server can send it on to the differences screen.
    window.addEventListener('pageshow', (e) => { if (e.persisted) window.location.reload(); });

    const form = document.getElementById('countForm');
    const inputs = Array.from(form.querySelectorAll('.au-count-input'));
    const done = document.getElementById('countDone');
    const submit = document.getElementById('submitCount');
    const find = document.getElementById('auFind');
    const chosen = document.getElementById('countItems').dataset.scope === 'chosen';
    const rows = Array.from(document.querySelectorAll('.au-count-item'));

    const update = () => {
        const n = inputs.filter((i) => i.value.trim() !== '').length;
        done.textContent = n;
        submit.disabled = n === 0;
    };
    const filter = () => {
        const q = find.value.trim().toLowerCase();
        rows.forEach((r) => {
            const typed = r.querySelector('.au-count-input')?.value.trim() !== '' && r.querySelector('.au-count-input') !== null;
            const match = q === '' ? !chosen : r.dataset.name.includes(q);
            r.hidden = !(match || (chosen && typed));
        });
    };
    inputs.forEach((i) => i.addEventListener('input', () => { i.value = i.value.replace(/[^0-9]/g, ''); update(); }));
    find.addEventListener('input', filter);
    filter();
    update();

    // The shared confirm dialog asks first for Submit count, and for a scope chip that would drop typed
    // counts (only a category drops any: counts for items of other categories). Cancel keeps everything.
    const ask = (message, title, ok, variant) => {
        form.setAttribute('data-confirm', message);
        form.setAttribute('data-confirm-title', title);
        form.setAttribute('data-confirm-ok', ok);
        form.setAttribute('data-confirm-variant', variant);
    };
    const dropped = (value) => {
        const m = /^scope:category:(.*)$/.exec(value || '');
        if (!m) return 0;
        return rows.filter((r) => {
            const box = r.querySelector('.au-count-input');
            return box && box.value.trim() !== '' && r.dataset.category !== m[1];
        }).length;
    };
    form.querySelectorAll('button[type=submit]').forEach((b) => b.addEventListener('click', () => {
        const n = dropped(b.value);
        if (b === submit) {
            ask("The counted numbers can't be changed after this. You'll see the differences next.", 'Submit this count?', 'Submit count', 'primary');
        } else if (n > 0) {
            ask('Counts for ' + n + ' ' + (n === 1 ? 'item' : 'items') + ' outside the new scope will be removed.', 'Change scope?', 'Change scope', 'danger');
        } else {
            form.removeAttribute('data-confirm');
        }
    }));
    // Enter in a count box moves to the next box (it must never press a scope chip or submit).
    inputs.forEach((i, n) => i.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const next = inputs.slice(n + 1).find((el) => !el.closest('tr').hidden);
        if (next) next.focus();
    }));
})();
</script>
