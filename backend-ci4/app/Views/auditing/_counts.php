<?php
/**
 * Auditing > Stock Count: the list of counts and "Start a count".
 * @var string $base   'admin' | 'staff'
 * @var bool   $owner
 * @var list<array> $counts  App\Libraries\StockCount::listFor()
 * @var list<string> $categories
 */
use App\Libraries\OnceToken;
use App\Libraries\StockCount;

$ago = static function (?string $when): string {
    if ($when === null) {
        return '';
    }
    $days = (int) floor((strtotime(date('Y-m-d')) - strtotime(substr($when, 0, 10))) / 86400);

    return $days <= 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago');
};
$when = static function (?string $at): string {
    if ($at === null) {
        return '—';
    }

    return time() - strtotime($at) < 120 ? 'Just now' : date('M j, Y g:i A', strtotime($at));
};
$me = (int) ($me ?? 0);
/**
 * The row's next step: [label, url, 'primary' | 'secondary'], or [gray text, null, null] when it is
 * someone else's turn (the owner looking at a staff count still being counted / given reasons).
 */
$action = static function (array $c) use ($base, $owner, $me): array {
    $id     = (int) $c['count_id'];
    $review = site_url($base . '/auditing/count/' . $id . '/review');
    $status = $c['status'];
    if (! $owner || (int) $c['counted_by'] === $me) {
        return match ($status) {
            StockCount::DRAFT   => ['Continue counting', site_url($base . '/auditing/count/' . $id), 'primary'],
            StockCount::REASONS => ['Add reasons', $review, 'primary'],
            default             => ['View', $review, 'secondary'],
        };
    }

    return match ($status) {
        StockCount::PENDING => ['Review', $review, 'primary'],
        StockCount::DRAFT   => ['Staff is counting', null, null],
        StockCount::REASONS => ['Staff adds reasons', null, null],
        default             => ['View', $review, 'secondary'],
    };
};
?>
<div class="au-panel" id="stockCounts">
    <div class="au-head">
        <div>
            <p class="au-title"><strong>Stock counts</strong></p>
            <p class="au-sub">Count the shelf, compare with the system, and let the owner approve the difference.</p>
        </div>
        <form method="post" action="<?= site_url($base . '/auditing/count/start') ?>" class="au-start" id="startCount" data-submit-once>
            <?= csrf_field() ?>
            <?= OnceToken::field('stock_count_start') ?>
            <div>
                <label for="auScope" class="visually-hidden">What to count</label>
                <select name="scope" id="auScope">
                    <option value="all">All items</option>
                    <option value="category">One category</option>
                    <option value="chosen">Chosen items</option>
                </select>
            </div>
            <div id="auCategoryBox" hidden>
                <label for="auCategory" class="visually-hidden">Category</label>
                <select name="category" id="auCategory">
                    <?php foreach ($categories as $c): ?><option value="<?= esc($c, 'attr') ?>"><?= esc($c) ?></option><?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-success au-btn">Start a count</button>
        </form>
    </div>

    <div class="data-table-wrap">
        <table class="data-table au-table" id="countList">
            <thead>
                <tr><th>Count</th><th>Covers</th><th>Counted by</th><th>Counted</th><th>Status</th><?php if ($owner): ?><th class="num">Variance (₱)</th><?php else: ?><th class="num">Variance (pcs)</th><?php endif; ?><th class="au-act"><span class="visually-hidden">Action</span></th></tr>
            </thead>
            <tbody>
                <?php if ($counts === []): ?>
                    <tr><td colspan="7" class="text-center py-4 au-muted">No stock counts yet. Start one above.</td></tr>
                <?php endif; ?>
                <?php foreach ($counts as $c): ?>
                    <?php
                    $status = $c['status'];
                    $class  = explode(' ', $status)[0];
                    $at     = $c['submitted_at'] ?? $c['started_at'];
                    [$label, $href, $kind] = $action($c);
                    ?>
                    <tr class="au-count-row" data-count="<?= (int) $c['count_id'] ?>">
                        <td><strong class="au-count-no">#<?= (int) $c['count_id'] ?></strong></td>
                        <td><?= esc(StockCount::covers($c, (int) $c['items'])) ?></td>
                        <td><?= esc($c['counted_by_name'] ?? '—') ?></td>
                        <td>
                            <?= esc($status === StockCount::DRAFT ? 'Started ' . $when($c['started_at']) : $when($at)) ?>
                            <?php if ($status === StockCount::PENDING): ?>
                                <span class="au-late"> · <?= esc($ago($at)) ?><?= (int) $c['movements'] > 0 ? ' · ' . (int) $c['movements'] . ' ' . ((int) $c['movements'] === 1 ? 'stock movement' : 'stock movements') . ' since' : '' ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="au-badge s-<?= esc($class, 'attr') ?>"><?= esc(StockCount::LABELS[$status] ?? $status) ?></span>
                            <?php if ($status === StockCount::REJECTED && ! empty($c['review_note'])): ?><span class="au-reject-note">"<?= esc($c['review_note']) ?>"</span><?php endif; ?>
                        </td>
                        <td class="num">
                            <?php if ($status === StockCount::DRAFT || ($status === StockCount::REJECTED)): ?>—
                            <?php elseif ($owner): ?><?= esc(StockCount::signed($c['variance']['php'], 2)) ?>
                            <?php else: ?><?= esc(StockCount::signed($c['variance']['pcs'])) ?>
                            <?php endif; ?>
                        </td>
                        <td class="au-act">
                            <?php if ($href !== null): ?>
                                <a href="<?= esc($href, 'attr') ?>" class="btn au-btn au-btn-sm <?= $kind === 'primary' ? 'btn-success' : 'au-btn-light' ?> au-next"><?= esc($label) ?> <span aria-hidden="true">›</span></a>
                            <?php else: ?>
                                <span class="au-muted au-turn"><?= esc($label) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
(() => {
    const scope = document.getElementById('auScope');
    const box = document.getElementById('auCategoryBox');
    const sync = () => { box.hidden = scope.value !== 'category'; };
    scope.addEventListener('change', sync);
    sync();
})();
</script>
