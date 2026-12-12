<?php // app/Views/staff/dashboard.php ?>
<?= $this->extend('layouts/staff_layout') ?>

<?= $this->section('header_actions') ?>
<div style="min-width:260px;">
    <div class="input-group">
        <span class="input-group-text bg-white border-0"><i class="bi bi-search"></i></span>
        <input type="search" class="form-control border-0" placeholder="Quick Search">
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('content') ?>

<style>
.dash-alert {
    background: #fff; border: 1px solid var(--accent-maroon); border-radius: var(--radius-card);
    padding: 18px 22px; display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 20px;
}
.dash-alert .icon { color: var(--accent-maroon); font-size: 28px; flex-shrink: 0; display: inline-block; }
.dash-alert .title { font-weight: 800; font-size: 16px; }
.dash-alert .sub { color: #666; font-size: 13px; }

.dash-stat {
    background: #fff; border-radius: var(--radius-card); padding: 20px 22px; display: flex; align-items: center; gap: 16px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06); height: 100%; text-decoration: none; color: inherit;
    transition: box-shadow 0.15s ease;
}
a.dash-stat:hover { box-shadow: 0 2px 8px rgba(31, 38, 23, .08); cursor: pointer; }
.dash-stat .icon { font-size: 26px; flex-shrink: 0; }
.dash-stat .label { color: #444; font-size: 14px; }
.dash-stat .value { font-size: 26px; font-weight: 800; line-height: 1.15; }
.dash-stat .trend { margin-left: auto; text-align: right; font-size: 12px; color: #666; }
.dash-stat .trend .pct { color: #2f6431; font-weight: 700; }
.dash-stat .trend .pct.down { color: var(--accent-maroon); }

.panel-box { background: #fff; border-radius: var(--radius-card); padding: 20px 22px; box-shadow: 0 1px 3px rgba(0,0,0,.06); height: 100%; display: flex; flex-direction: column; }
.panel-empty { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; gap: 6px; padding: 24px 10px; color: #888; font-size: 14px; }
.panel-empty i { font-size: 30px; color: #a9a79f; }
.panel-box h6 { font-weight: 800; font-size: 15px; margin-bottom: 14px; }

.sold-row { display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 4px; }
.sold-track { height: 8px; background: #e4e2dc; border-radius: 4px; overflow: hidden; margin-bottom: 14px; }
.sold-track > span { display: block; height: 100%; background: var(--green-text); border-radius: 4px; }

.lowstock-row { display: flex; justify-content: space-between; align-items: center; padding: 9px 0; border-bottom: 1px solid #f2f2f2; }
.lowstock-row:last-child { border-bottom: none; }
.lowstock-row .name { font-weight: 600; font-size: 14px; }
.lowstock-row .stock { color: #888; font-size: 12px; }

.recent-row { display: flex; justify-content: space-between; align-items: center; padding: 9px 0; border-bottom: 1px solid #f2f2f2; }
.recent-row:last-child { border-bottom: none; }
.recent-row .name { font-weight: 700; font-size: 14px; }
.recent-row .sub { color: #888; font-size: 12px; }
.recent-row .amt { text-align: right; font-weight: 700; }
.recent-row .amt small { display: block; font-weight: 400; color: #888; font-size: 11px; }

.panel-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; margin-bottom: 14px; }
.panel-head h6 { margin-bottom: 0; }
.view-all { font-size: 13px; font-weight: 600; color: #2F5A27; text-decoration: none; white-space: nowrap; }
.view-all:hover { text-decoration: underline; }
.view-all:focus-visible { outline: 2px solid #4b6a3f; outline-offset: 2px; border-radius: 4px; }
.qa-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; flex: 1; align-content: start; }
@media (max-width: 575px) { .qa-grid { grid-template-columns: 1fr; } }
.qa-btn { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; text-align: center; padding: 18px 14px; border-radius: var(--radius-control); font-weight: 700; text-decoration: none; }
/* .qa-btn.primary colors: shared primary-button rules */
.qa-btn.outline { background: #fff; border: 1px solid #ccc; color: #1c1c1c; }
</style>

<div class="page-wrap">
    <?php if (!empty($success)): ?><div class="alert alert-success"><?= esc($success) ?></div><?php endif; ?>

    <?php if (!empty($alertItem)): ?>
    <div class="dash-alert">
        <div class="d-flex align-items-center gap-3">
            <span class="icon"><i class="bi bi-exclamation-triangle"></i></span>
            <?php
                $needs      = (int) ($reorderSummary['needs'] ?? 0);
                $onOrder    = (int) ($reorderSummary['on_order'] ?? 0);
                $outOfStock = (int) ($reorderSummary['out_of_stock'] ?? 0);
                $atRop      = (int) ($reorderSummary['at_reorder_point'] ?? 0);
                $parts      = [];
                if ($outOfStock > 0) { $parts[] = $outOfStock . ' out of stock'; }
                if ($atRop > 0)      { $parts[] = $atRop . ' at reorder point'; }
                if ($onOrder > 0)    { $parts[] = $onOrder . ' already ordered'; }
            ?>
            <div>
                <div class="title"><?= $needs ?> item<?= $needs === 1 ? '' : 's' ?> need<?= $needs === 1 ? 's' : '' ?> reordering</div>
                <div class="sub"><?= $needs > 0 ? esc(implode(' · ', $parts)) : 'Everything below its reorder point is already on order' ?></div>
                <div class="sub"><?= esc(($alertItem['item_name'] ?? 'An item') . (! empty($alertItem['size']) ? ' (Size ' . $alertItem['size'] . ')' : '')) ?> is at its Reorder At number.</div>
            </div>
        </div>
        <?php if (! empty($alertNotice)): ?>
            <?php /* Already notified for this size (any staff account or page): no second notification. */ ?>
            <div class="text-end">
                <button type="button" class="btn btn-success notify-btn" disabled>Owner notified</button>
                <div class="small text-muted mt-1"><?= esc(\App\Models\ReorderNoticeModel::summary($alertNotice)) ?></div>
            </div>
        <?php else: ?>
        <form method="post" action="<?= site_url('staff/dashboard/notify') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="item_id" value="<?= esc($alertItem['item_id'] ?? '') ?>">
            <button type="submit" class="btn btn-success notify-btn">Notify Owner</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php
        $salesTrendPct = $salesTrendPct ?? '0%';
        $salesTrendUp  = strpos($salesTrendPct, '-') !== 0;
        $salesTrendAbs = ltrim($salesTrendPct, '-');
    ?>
    <div class="row g-3 mb-3">
        <div class="col-md-3">
            <a href="<?= site_url('staff/inventory') ?>" class="dash-stat">
                <span class="icon"><i class="bi bi-box-seam"></i></span>
                <div><div class="label">Total Stock on hand</div><div class="value"><?= number_format($totalStock ?? 0) ?></div></div>
            </a>
        </div>
        <div class="col-md-3">
            <a href="<?= site_url('staff/sales') . '?tab=receipts' ?>" class="dash-stat">
                <span class="icon"><i class="bi bi-cash-coin"></i></span>
                <div><div class="label">Sales Today</div><div class="value">₱<?= number_format($salesToday ?? 0, 0) ?></div></div>
                <div class="trend"><span class="pct <?= $salesTrendUp ? '' : 'down' ?>"><?= $salesTrendUp ? '▲' : '▼' ?> <?= esc($salesTrendAbs) ?></span><br>vs yesterday</div>
            </a>
        </div>
        <div class="col-md-3">
            <a href="<?= site_url('staff/sales') . '?tab=receipts&date=' . date('Y-m-d', strtotime('-1 day')) ?>" class="dash-stat">
                <span class="icon"><i class="bi bi-calendar2-minus"></i></span>
                <div><div class="label">Sales Yesterday</div><div class="value">₱<?= number_format($salesYesterday ?? 0, 0) ?></div></div>
            </a>
        </div>
        <div class="col-md-3">
            <div class="dash-stat">
                <span class="icon"><i class="bi bi-calendar-check"></i></span>
                <div><div class="label">Transaction Today</div><div class="value"><?= esc($txnToday ?? 0) ?></div></div>
                <div class="trend"><?= ($txnDelta ?? 0) >= 0 ? '+' . esc($txnDelta) . ' more' : esc(abs($txnDelta)) . ' fewer' ?><br>than yesterday</div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="panel-box">
                <h6>Items Sold Today</h6>
                <?php if (empty($itemsSoldToday)): ?>
                    <div class="panel-empty"><i class="bi bi-receipt"></i>No sales today yet. <a href="<?= site_url('staff/sales') ?>">Open POS</a></div>
                <?php else: ?>
                    <?php foreach ($itemsSoldToday as $row): ?>
                        <div class="sold-row"><span><?= esc($row['item_name'] ?? $row['item_id']) ?> x<?= esc($row['qty']) ?></span><strong>₱<?= number_format($row['line_total'], 0) ?></strong></div>
                        <div class="sold-track"><span style="width: <?= round(($row['line_total'] / $maxLine) * 100) ?>%"></span></div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="panel-box">
                <div class="panel-head">
                    <h6>Recent Transactions</h6>
                    <?php if (! empty($recentTransactions)): ?><a class="view-all" href="<?= site_url('staff/sales') . '?tab=receipts' ?>">View all</a><?php endif; ?>
                </div>
                <?php if (empty($recentTransactions)): ?>
                    <div class="panel-empty"><i class="bi bi-clock-history"></i>No sales yet.</div>
                <?php else: ?>
                    <?php foreach (array_slice($recentTransactions, 0, 3) as $t): ?>
                        <div class="recent-row">
                            <div>
                                <div class="name"><?php foreach ($t['items'] as $l): ?><?= esc($l['item_name'] ?? $l['item_id']) ?> x<?= esc($l['quantity_sold']) ?> <?php endforeach; ?></div>
                                <div class="sub">Walk-in Customer</div>
                            </div>
                            <div class="amt">₱<?= number_format($t['total_amount'], 0) ?><small><?= esc(date('g:i A', strtotime($t['sale_date']))) ?></small></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="panel-box">
                <div class="panel-head">
                    <h6>Low Stock Items</h6>
                    <?php if (! empty($lowStockItems)): ?><a class="view-all" href="<?= site_url('staff/reorder-alerts') ?>">View all</a><?php endif; ?>
                </div>
                <?php if (empty($lowStockItems)): ?>
                    <div class="text-muted small">All items are well stocked.</div>
                <?php else: ?>
                    <?php foreach (array_slice($lowStockItems, 0, 3) as $li): ?>
                        <div class="lowstock-row">
                            <div>
                                <div class="name"><?= esc($li['item_name']) ?></div>
                                <div class="stock">Stock: <?= esc($li['current_stock']) ?></div>
                            </div>
                            <span class="status-pill <?= $li['status_label'] === 'Critical' ? 'red' : 'amber' ?>"><?= esc($li['status_label']) ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="panel-box">
                <h6>Quick Actions</h6>
                <div class="qa-grid">
                    <a href="<?= site_url('staff/log-transaction') ?>" class="qa-btn primary"><i class="bi bi-plus-circle"></i> Log New Transaction</a>
                    <a href="<?= site_url('staff/sales') ?>" class="qa-btn outline"><i class="bi bi-cart3"></i> Point of Sale</a>
                    <a href="<?= site_url('staff/inventory') ?>" class="qa-btn outline"><i class="bi bi-box-seam"></i> Check Inventory</a>
                    <a href="<?= site_url('staff/reorder-alerts') ?>" class="qa-btn outline"><i class="bi bi-bell"></i> Reorder Alerts</a>
                </div>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
