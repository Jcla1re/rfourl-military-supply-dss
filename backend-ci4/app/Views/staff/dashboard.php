<?php // app/Views/staff/dashboard.php ?>
<?= $this->extend('layouts/staff_layout') ?>

<?= $this->section('content') ?>

<style>
/* The page's width comes from the window, never from its content (as on the Owner dashboard): without it a
   long one-line sale in Today's Sales would widen the page instead of ending in an ellipsis. */
.page-wrap.dash-page { contain: inline-size; }

/* Reorder banner: the Owner dashboard's (admin/dashboard.php), copied. Red when items need reordering;
   a thin ring pulses around it only when something is out of stock; calm grey when everything below its
   reorder point is already on order. */
.dash-alert {
    background: #FDF3F1;
    border: 2px solid #E9A59B;
    border-radius: var(--radius-card);
    padding: 16px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 20px;
    box-shadow: 0 2px 6px rgba(192, 57, 43, .06);
}
.dash-alert .icon {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    background: #C0392B; color: #FFFFFF; font-size: 22px; /* solid, no border */
}
.dash-alert .title { font-weight: 600; font-size: 16px; color: #7A2020; line-height: 1.35; }
.dash-alert .sub { font-weight: 400; font-size: 14px; color: #8E3A30; }
.dash-alert--calm { background: #fff; border-color: #E2DFD6; box-shadow: none; }
.dash-alert--calm .icon { background: #6B6F60; }
.dash-alert--calm .title { color: #1F2617; }
.dash-alert--calm .sub { color: #5C6152; }
.dash-alert--urgent { animation: dashAlertRing 2.2s ease infinite; }

/* View Reorder Alerts: solid red when something needs reordering, a quiet outline in the calm state.
   Colours go through Bootstrap's own .btn variables, so hover/active/focus all follow them. */
.dash-alert-btn {
    --bs-btn-padding-x: 18px; --bs-btn-padding-y: 8px; --bs-btn-font-weight: 600; --bs-btn-border-width: 1.5px;
    --bs-btn-bg: #C0392B; --bs-btn-color: #fff; --bs-btn-border-color: #C0392B;
    --bs-btn-hover-bg: #A93226; --bs-btn-hover-color: #fff; --bs-btn-hover-border-color: #A93226;
    --bs-btn-active-bg: #A93226; --bs-btn-active-color: #fff; --bs-btn-active-border-color: #A93226;
    white-space: nowrap;
}
.dash-alert-btn--outline {
    --bs-btn-bg: #fff; --bs-btn-color: #1F2617; --bs-btn-border-color: #B5AF9E;
    --bs-btn-hover-bg: #F5F3EE; --bs-btn-hover-color: #1F2617; --bs-btn-hover-border-color: #8A8D7E;
    --bs-btn-active-bg: #F5F3EE; --bs-btn-active-color: #1F2617; --bs-btn-active-border-color: #8A8D7E;
}
/* Keyboard focus: a white gap and a ring in the button's own colour (beats the theme's green ring). */
.dash-alert .dash-alert-btn:focus-visible:not(#focus-boost) {
    background-color: var(--bs-btn-bg); color: var(--bs-btn-color); border-color: var(--bs-btn-border-color);
    box-shadow: 0 0 0 2px #fff, 0 0 0 5px rgba(192, 57, 43, .45);
}
.dash-alert .dash-alert-btn--outline:focus-visible:not(#focus-boost) { box-shadow: 0 0 0 2px #fff, 0 0 0 5px rgba(74, 103, 65, .45); }
/* Pulse ring: moves out 6px from the edge while fading, then comes back. Only the shadow animates. */
@keyframes dashAlertRing {
    0%, 100% { box-shadow: 0 0 0 0 rgba(192, 57, 43, .25); }
    50%      { box-shadow: 0 0 0 6px rgba(192, 57, 43, 0); }
}
@media (prefers-reduced-motion: reduce) {
    .dash-alert--urgent { animation: none; }
}

/* Stat cards: the Owner dashboard's (no icons). Label top-left, the number, an optional line under it;
   a chevron top-right; on hover an inset border and a soft shadow. */
.dash-stat {
    background: #fff;
    border-radius: var(--radius-card);
    padding: 18px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06);
    height: 100%;
    text-decoration: none;
    color: inherit;
}
.dash-stat .label { color: #5C6152; font-size: 16px; font-weight: 500; line-height: 1.5; }
a.dash-stat { position: relative; transition: box-shadow .15s ease; }
a.dash-stat, a.dash-stat:hover, a.dash-stat:focus { color: inherit; text-decoration: none; }
a.dash-stat .label { padding-right: 22px; } /* room for the chevron */
a.dash-stat .chev {
    position: absolute; top: 18px; right: 18px;
    font-size: 18px; line-height: 24px; color: #8A8D7E;
    transition: color .15s ease, transform .15s ease;
}
a.dash-stat:hover { box-shadow: inset 0 0 0 1px #B5AF9E, 0 4px 14px rgba(44, 58, 30, .08); cursor: pointer; }
a.dash-stat:hover .chev { color: #1F2617; transform: translateX(2px); }
a.dash-stat:focus-visible:not(#focus-boost) { outline: none; box-shadow: inset 0 0 0 1px #4A6741, 0 0 0 3px rgba(74, 103, 65, .18); }
@media (prefers-reduced-motion: reduce) {
    a.dash-stat .chev { transition: none; }
    a.dash-stat:hover .chev { transform: none; }
}
.dash-stat .value { font-size: 32px; font-weight: 600; line-height: 1.1; font-variant-numeric: tabular-nums; }
.dash-stat .value .unit { font-size: 14px; font-weight: 500; color: #5C6152; margin-left: 4px; }
.dash-stat .foot { font-size: 14px; font-weight: 400; color: #5C6152; }

/* Panels: Today's Sales and Items to Reorder. */
.panel-box { background: #fff; border-radius: var(--radius-card); padding: 20px 22px; box-shadow: 0 1px 3px rgba(0,0,0,.06); height: 100%; display: flex; flex-direction: column; min-width: 0; }
.panel-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 8px; min-height: 36px; }
.panel-head h2 { font-size: 18px; font-weight: 600; margin: 0; }
.panel-empty { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; gap: 6px; padding: 24px 10px; color: #5C6152; font-size: 13px; }
.panel-empty i { font-size: 30px; color: #a9a79f; }

.dash-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid #f2f2f2; min-width: 0; }
.dash-row:last-child { border-bottom: none; }
.dash-row .main { min-width: 0; flex: 1; }
.dash-row .name { font-size: 14px; font-weight: 500; color: #1F2617; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
/* Items to Reorder: the whole name and size, on two lines if it must (Today's Sales stays on one line). */
.reorder-row .name { white-space: normal; overflow-wrap: anywhere; }
.dash-row .meta { font-size: 13px; font-weight: 400; color: #5C6152; }
.dash-row .amt { font-size: 14px; font-weight: 600; white-space: nowrap; font-variant-numeric: tabular-nums; }
.dash-row .status-pill { font-size: 12px; font-weight: 500; white-space: nowrap; flex-shrink: 0; }

/* View all / Open Point of Sale: a green text button with a › that moves on hover. The negative side
   margin keeps the text lined up with the panel's edge while the hover background reaches past it. */
.dash-link {
    display: inline-flex; align-items: center; gap: 4px;
    min-height: 36px; padding: 0 8px; margin-right: -8px;
    border-radius: 8px; background: transparent;
    color: #3B5434; font-size: 14px; font-weight: 500; text-decoration: none; white-space: nowrap;
    transition: background-color .15s ease;
}
.panel-empty .dash-link { margin-right: 0; }
.dash-link .arr { font-size: 16px; line-height: 1; transition: transform .15s ease; }
.dash-link:hover, .dash-link:focus { color: #3B5434; text-decoration: none; }
.dash-link:hover { background: #EEF4EA; }
.dash-link:hover .arr { transform: translateX(2px); }
.dash-link:focus-visible:not(#focus-boost) { outline: none; box-shadow: 0 0 0 3px rgba(74, 103, 65, .35); }
@media (prefers-reduced-motion: reduce) {
    .dash-link, .dash-link .arr { transition: none; }
    .dash-link:hover .arr { transform: none; }
}
</style>

<div class="page-wrap dash-page">
    <?php if (! empty($success)): ?><div class="alert alert-success"><?= esc($success) ?></div><?php endif; ?>

    <?php
        $needs      = (int) ($reorderSummary['needs'] ?? 0);
        $onOrder    = (int) ($reorderSummary['on_order'] ?? 0);
        $outOfStock = (int) ($reorderSummary['out_of_stock'] ?? 0);
        $atRop      = (int) ($reorderSummary['at_reorder_point'] ?? 0);
    ?>
    <?php if ($needs > 0 || $onOrder > 0): ?>
    <?php
        // The Owner dashboard's banner rule (admin/dashboard.php), with a link instead of Review Alerts.
        if ($needs > 0) {
            $parts = [];
            if ($outOfStock > 0) { $parts[] = $outOfStock . ' out of stock'; }
            if ($atRop > 0)      { $parts[] = $atRop . ' at reorder point'; }
            if ($onOrder > 0)    { $parts[] = $onOrder . ' already ordered'; }
            $bannerTitle = $needs . ' item' . ($needs === 1 ? '' : 's') . ' need' . ($needs === 1 ? 's' : '') . ' reordering';
            $bannerSub   = implode(' · ', $parts);
            $bannerClass = $outOfStock > 0 ? 'dash-alert--urgent' : '';
        } else {
            // Everything below its reorder point is already on order: nothing to do but wait.
            $bannerTitle = 'No items need reordering';
            $bannerSub   = $onOrder === 1
                ? '1 item below its reorder point is already on order.'
                : $onOrder . ' items below their reorder point are already on order.';
            $bannerClass = 'dash-alert--calm';
        }
    ?>
    <div class="dash-alert <?= $bannerClass ?>">
        <div class="d-flex align-items-center gap-3">
            <span class="icon" aria-hidden="true"><i class="bi <?= $needs > 0 ? 'bi-exclamation-triangle' : 'bi-truck' ?>"></i></span>
            <div>
                <div class="title"><?= esc($bannerTitle) ?></div>
                <div class="sub"><?= esc($bannerSub) ?></div>
            </div>
        </div>
        <a href="<?= site_url('staff/reorder-alerts') ?>" class="btn dash-alert-btn<?= $needs > 0 ? '' : ' dash-alert-btn--outline' ?>">View Reorder Alerts</a>
    </div>
    <?php endif; ?>

    <?php
        $stock    = (int) round((float) ($totalStock ?? 0));
        $units    = (int) ($unitsSoldToday ?? 0);
        $receipts = (int) ($receiptsToday ?? 0);
        $receiptsLine = match (true) {
            $receipts === 0 => 'No receipts yet',
            $receipts === 1 => '1 receipt',
            default         => number_format($receipts) . ' receipts',
        };
    ?>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <a href="<?= site_url('staff/inventory') ?>" class="dash-stat">
                <div class="label">Total Stock on Hand</div>
                <div class="value"><?= number_format($stock) ?><span class="unit">unit<?= $stock === 1 ? '' : 's' ?></span></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
        <div class="col-md-4">
            <a href="<?= site_url('staff/sales') . '?tab=receipts' ?>" class="dash-stat">
                <div class="label">Sales Today</div>
                <div class="value">₱<?= number_format((float) ($salesToday ?? 0), 0) ?></div>
                <div class="foot"><?= esc($receiptsLine) ?></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
        <div class="col-md-4">
            <a href="<?= site_url('staff/sales') . '?tab=receipts' ?>" class="dash-stat">
                <div class="label">Items Sold Today</div>
                <div class="value"><?= number_format($units) ?><span class="unit">unit<?= $units === 1 ? '' : 's' ?></span></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <section class="panel-box" aria-labelledby="todaysSalesTitle">
                <div class="panel-head">
                    <h2 id="todaysSalesTitle">Today's Sales</h2>
                    <?php if (! empty($todaysSales)): ?>
                        <a class="dash-link" href="<?= site_url('staff/sales') . '?tab=receipts' ?>">View all<span class="arr" aria-hidden="true">›</span></a>
                    <?php endif; ?>
                </div>
                <?php if (empty($todaysSales)): ?>
                    <div class="panel-empty">
                        <i class="bi bi-receipt" aria-hidden="true"></i>
                        <div>No sales today yet.</div>
                        <a class="dash-link" href="<?= site_url('staff/sales') ?>">Open Point of Sale<span class="arr" aria-hidden="true">›</span></a>
                    </div>
                <?php else: ?>
                    <?php foreach ($todaysSales as $t): ?>
                        <?php
                            // At most two item names, then "+N more".
                            $names = array_map(
                                static fn ($l) => ($l['item_name'] ?? $l['item_id']) . ' ×' . (int) $l['quantity_sold'],
                                $t['items'] ?? []
                            );
                            $more  = count($names) - 2;
                            $label = implode(', ', array_slice($names, 0, 2)) . ($more > 0 ? ', +' . $more . ' more' : '');
                        ?>
                        <div class="dash-row sale-row">
                            <div class="main">
                                <div class="name" title="<?= esc(implode(', ', $names), 'attr') ?>"><?= esc($label) ?></div>
                                <div class="meta">#<?= esc($t['receipt_no']) ?> · <?= esc(date('g:i A', strtotime($t['sale_date']))) ?></div>
                            </div>
                            <div class="amt">₱<?= number_format((float) $t['total_amount'], 0) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </div>
        <div class="col-lg-6">
            <section class="panel-box" aria-labelledby="reorderTitle">
                <div class="panel-head">
                    <h2 id="reorderTitle">Items to Reorder</h2>
                    <?php if (! empty($reorderItems)): ?>
                        <a class="dash-link" href="<?= site_url('staff/reorder-alerts') ?>">View all<span class="arr" aria-hidden="true">›</span></a>
                    <?php endif; ?>
                </div>
                <?php if (empty($reorderItems)): ?>
                    <div class="panel-empty">
                        <i class="bi bi-check2-circle" aria-hidden="true"></i>
                        <div>Nothing needs reordering right now.</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($reorderItems as $r): ?>
                        <?php $empty = $r['current_stock'] <= 0; ?>
                        <div class="dash-row reorder-row">
                            <div class="main">
                                <div class="name" title="<?= esc($r['name'], 'attr') ?>"><?= esc($r['name']) ?></div>
                                <div class="meta"><?= number_format(max(0, $r['current_stock'])) ?> left · reorder at <?= number_format($r['reorder_at']) ?></div>
                            </div>
                            <span class="status-pill <?= $empty ? 'red' : 'amber' ?>"><?= $empty ? 'Out of stock' : 'At reorder point' ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
