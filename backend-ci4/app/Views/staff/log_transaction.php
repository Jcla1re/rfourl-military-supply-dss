<?= $this->extend('layouts/staff_layout') ?>

<?= $this->section('content') ?>

<?php $types = $types ?? []; $changes = $changes ?? []; ?>

<style>
/* Section labels: "Record a stock change" and "Checks". */
.lt-label { font-size: 12px; font-weight: 600; line-height: 1.4; text-transform: uppercase; letter-spacing: .08em; color: #5C6152; margin: 0 0 12px; }

/* The cards: icon in a rounded square on the left, title and one line under it on the right. */
.lt-types { display: grid; gap: 16px; margin-bottom: 28px; }
.lt-types--4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.lt-types--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
@media (max-width: 1100px) { .lt-types--4, .lt-types--3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 760px) { .lt-types--4, .lt-types--3 { grid-template-columns: 1fr; } }
a.lt-type-card {
    display: flex; align-items: flex-start; gap: 14px;
    background: #fff; border: 1px solid #E8E5DC; border-radius: 16px; padding: 18px;
    text-decoration: none; color: #1F2617; min-width: 0;
    transition: border-color .15s ease, box-shadow .15s ease;
}
a.lt-type-card:hover, a.lt-type-card:focus { color: #1F2617; text-decoration: none; }
a.lt-type-card:hover { border-color: #B5AF9E; box-shadow: 0 4px 14px rgba(44, 58, 30, .08); }
a.lt-type-card:focus-visible:not(#focus-boost) { outline: 3px solid rgba(74, 103, 65, .45); outline-offset: 2px; border-color: #4A6741; }
.lt-type-card .icon {
    flex-shrink: 0; width: 40px; height: 40px; border-radius: 10px;
    display: inline-flex; align-items: center; justify-content: center;
    background: #EEF4EA; color: #3B5434; font-size: 20px; line-height: 1;
}
.lt-type-card .text { min-width: 0; }
.lt-type-card .name { display: block; font-size: 16px; font-weight: 600; line-height: 1.35; color: #1F2617; }
.lt-type-card .sub { display: block; font-size: 14px; line-height: 1.45; color: #5C6152; margin-top: 2px; }
@media (prefers-reduced-motion: reduce) { a.lt-type-card { transition: none; } }

/* Recent stock changes: the staff dashboard's panel and its "View all" link. */
.lt-panel { background: #fff; border: 1px solid #E8E5DC; border-radius: 16px; padding: 20px 22px; }
.lt-panel-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 4px; min-height: 36px; flex-wrap: wrap; }
.lt-panel-head h2 { font-size: 18px; font-weight: 600; color: #1F2617; margin: 0; }
.lt-link {
    display: inline-flex; align-items: center; gap: 4px;
    min-height: 36px; padding: 0 8px; margin-right: -8px; border-radius: 8px;
    color: #3B5434; font-size: 14px; font-weight: 500; text-decoration: none; white-space: nowrap;
    transition: background-color .15s ease;
}
.lt-link .arr { font-size: 16px; line-height: 1; transition: transform .15s ease; }
.lt-link:hover, .lt-link:focus { color: #3B5434; text-decoration: none; }
.lt-link:hover { background: #EEF4EA; }
.lt-link:hover .arr { transform: translateX(2px); }
.lt-link:focus-visible:not(#focus-boost) { outline: none; box-shadow: 0 0 0 3px rgba(74, 103, 65, .35); }
@media (prefers-reduced-motion: reduce) { .lt-link, .lt-link .arr { transition: none; } .lt-link:hover .arr { transform: none; } }

.lt-changes { list-style: none; margin: 0; padding: 0; }
.lt-change { display: flex; gap: 14px; padding: 14px 0; border-bottom: 1px solid #EFEDE6; }
.lt-change:last-child { border-bottom: none; padding-bottom: 4px; }
.lt-change .dot {
    flex-shrink: 0; width: 36px; height: 36px; border-radius: 50%;
    display: inline-flex; align-items: center; justify-content: center; font-size: 16px; line-height: 1;
}
.lt-change .dot.is-up { background: #EEF4EA; color: #2F6B2A; }
.lt-change .dot.is-down { background: #FDECEA; color: #A1261B; }
.lt-change .dot.is-count { background: #F0EEE7; color: #5C6152; }
.lt-change .body { flex: 1; min-width: 0; }
.lt-change .line1 { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
.lt-change .what { font-size: 15px; font-weight: 500; color: #1F2617; overflow-wrap: anywhere; }
.lt-change .amt { flex-shrink: 0; font-size: 16px; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
.lt-change .amt.is-up { color: #2F6B2A; }
.lt-change .amt.is-down { color: #A1261B; }
.lt-change .amt.is-count { font-size: 14px; font-weight: 500; color: #5C6152; }
.lt-change .line2 { font-size: 14px; color: #3D4535; margin-top: 2px; overflow-wrap: anywhere; }
.lt-change .line2 .type { font-weight: 500; color: #1F2617; }
.lt-change .line3 { font-size: 13px; color: #5C6152; margin-top: 2px; }
</style>

<div class="page-wrap">
    <?php if (!empty($success)): ?><div class="alert alert-success" role="status"><?= esc($success) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert alert-danger" role="alert"><?= esc($error) ?></div><?php endif; ?>

    <?php
    $icons = ['restock' => 'bi-box-arrow-in-down', 'return' => 'bi-arrow-return-left', 'damaged' => 'bi-exclamation-triangle', 'adjustment' => 'bi-sliders'];
    $subs  = ['restock' => 'A supplier delivery arrived', 'return' => 'An item came back after inspection', 'damaged' => 'Remove an item from stock', 'adjustment' => 'Fix one item when you already know why'];
    // Auditing (B3): opened from here; staff have no sidebar link for it.
    $checks = [
        ['url' => 'staff/auditing/stock-count', 'id' => 'ltStockCount', 'icon' => 'bi-clipboard-check', 'name' => 'Stock Count', 'sub' => 'Count items on the shelf; the owner approves'],
        ['url' => 'staff/auditing/cash-count', 'id' => 'ltCashCount', 'icon' => 'bi-cash-stack', 'name' => 'End-of-Day Cash Count', 'sub' => 'Count the drawer before closing'],
        ['url' => 'staff/auditing/stock-card', 'id' => 'ltStockCard', 'icon' => 'bi-journal-text', 'name' => 'Stock Card', 'sub' => 'See an item’s in-and-out history'],
    ];
    ?>

    <section aria-labelledby="ltRecordLabel">
        <h2 class="lt-label" id="ltRecordLabel">Record a stock change</h2>
        <div class="lt-types lt-types--4">
            <?php foreach ($types as $key => $t): ?>
                <a href="<?= site_url('staff/log-transaction/' . $key) ?>" class="lt-type-card">
                    <span class="icon" aria-hidden="true"><i class="bi <?= esc($icons[$key] ?? 'bi-clipboard', 'attr') ?>"></i></span>
                    <span class="text">
                        <span class="name"><?= esc($t['label']) ?></span>
                        <span class="sub"><?= esc($subs[$key] ?? '') ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section aria-labelledby="ltChecksLabel">
        <h2 class="lt-label" id="ltChecksLabel">Checks</h2>
        <div class="lt-types lt-types--3">
            <?php foreach ($checks as $c): ?>
                <a href="<?= site_url($c['url']) ?>" class="lt-type-card" id="<?= esc($c['id'], 'attr') ?>">
                    <span class="icon" aria-hidden="true"><i class="bi <?= esc($c['icon'], 'attr') ?>"></i></span>
                    <span class="text">
                        <span class="name"><?= esc($c['name']) ?></span>
                        <span class="sub"><?= esc($c['sub']) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="lt-panel" aria-labelledby="ltRecentTitle">
        <div class="lt-panel-head">
            <h2 id="ltRecentTitle">Recent stock changes</h2>
            <a class="lt-link" id="ltFullHistory" href="<?= site_url('staff/auditing/stock-card') ?>">Full history in Stock Card<span class="arr" aria-hidden="true">›</span></a>
        </div>
        <?php if (empty($changes)): ?>
            <div class="empty-state"><i class="bi bi-journal-text" aria-hidden="true"></i> No transactions yet. Pick a type above to log one.</div>
        <?php else: ?>
            <ul class="lt-changes" id="ltChanges">
                <?php foreach ($changes as $c): ?>
                    <?php $parts = array_values(array_filter($c['parts'], static fn ($p) => trim((string) $p) !== '')); ?>
                    <li class="lt-change">
                        <span class="dot is-<?= esc($c['kind'], 'attr') ?>" aria-hidden="true"><i class="bi <?= esc($c['icon'], 'attr') ?>"></i></span>
                        <div class="body">
                            <div class="line1">
                                <span class="what"><?= esc($c['title']) ?></span>
                                <span class="amt is-<?= esc($c['amount_kind'], 'attr') ?>"><?= esc($c['amount']) ?></span>
                            </div>
                            <div class="line2"><span class="type"><?= esc($c['type']) ?></span><?php foreach ($parts as $p): ?> · <?= esc($p) ?><?php endforeach; ?></div>
                            <div class="line3"><?= esc($c['when']) ?> · by <?= esc($c['by']) ?></div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?= $this->endSection() ?>
