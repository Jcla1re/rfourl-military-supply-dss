<?php
/**
 * Sales & Demand Trends > Projection (B5). Rendered twice by admin/trend_analysis.php: $part = 'actions' (Export PDF /
 * Export CSV at the end of the tab row) and $part = 'panel' (everything in the tab).
 *
 * @var array         $projection    App\Libraries\DemandProjection::build()
 * @var array         $orders        App\Libraries\OrderSuggestion::build()
 * @var array         $projScope     ['type' => all|item|supplier|none, 'id', 'label']
 * @var array         $projSuppliers supplier id => label
 * @var string|null   $realSalesNote App\Libraries\RealSales::note()
 * @var array         $validation    App\Libraries\ProjectionValidation::build() (panel only)
 * @var callable      $itemPicker    the shared item picker markup (trend_analysis.php)
 * @var string        $part          'actions' | 'panel'
 */

use App\Libraries\OrderSuggestion;
use App\Libraries\ProjectionValidation;

$scope = $projScope;
$query = array_filter(['tab' => 'projection', 'item' => $scope['type'] === 'item' ? $scope['id'] : null, 'supplier' => in_array($scope['type'], ['supplier', 'none'], true) ? $scope['id'] : null], static fn ($v) => $v !== null && $v !== '');
$exportQuery = http_build_query(array_diff_key($query, ['tab' => 1]));

if (($part ?? 'panel') === 'actions'): ?>
    <div class="ts-actions proj-actions">
        <a class="ts-btn" id="projExportPdf" href="<?= esc(site_url('admin/trend-analysis/pdf') . ($exportQuery !== '' ? '?' . $exportQuery : ''), 'attr') ?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Export PDF</a>
        <a class="ts-btn" id="projExportCsv" href="<?= esc(site_url('admin/trend-analysis/projection/csv') . ($exportQuery !== '' ? '?' . $exportQuery : ''), 'attr') ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export CSV</a>
    </div>
<?php return; endif;

$today   = $orders['today'];
$rows    = $orders['rows'];
$listed  = array_values(array_filter($rows, static fn ($r) => in_array($r['status'], [OrderSuggestion::ORDER_NOW, OrderSuggestion::ORDER_BY, OrderSuggestion::ORDERED_SHORT], true)));
$noOrder = count(array_filter($rows, static fn ($r) => $r['status'] === OrderSuggestion::NONE_NEEDED));
$noSugg  = count(array_filter($rows, static fn ($r) => $r['status'] === OrderSuggestion::NO_SUGGESTION));
$noRop   = count(array_filter($rows, static fn ($r) => $r['status'] === OrderSuggestion::NO_ROP));
$dssRun  = $orders['dss_run_at'] ? date('M j, Y', strtotime($orders['dss_run_at'])) : 'not run yet';
$plural  = static fn (int $n, string $word): string => number_format($n) . ' ' . $word . ($n === 1 ? '' : 's');
$badge   = static fn (string $colour, string $text): string => '<span class="proj-badge proj-badge-' . esc($colour, 'attr') . '">' . esc($text) . '</span>';
$supUrl  = static fn (string $key): string => site_url('admin/trend-analysis') . '?' . http_build_query(['tab' => 'projection', 'supplier' => $key]);
// The sizes with nothing to order, one line per reason (supplier and all-items views).
$restLines = static function () use ($noOrder, $noRop, $noSugg, $plural, $orders): string {
    $html = '<p class="proj-foot" id="projRest">' . esc($plural($noOrder, 'item')) . ': no order needed.</p>';
    if ($noRop > 0) {
        $html .= '<p class="proj-foot" id="projNoRop">' . esc($plural($noRop, 'item') . ': ' . lcfirst(OrderSuggestion::noRopLabel($orders['lookback'] ?? null)) . '.') . '</p>';
    }
    if ($noSugg > 0) {
        $html .= '<p class="proj-foot" id="projNoSuggestion">' . esc($plural($noSugg, 'item')) . ': no suggestion yet — run the DSS.</p>';
    }

    return $html;
};
$onOrderCell = static function (array $r) use ($today): string {
    if ($r['on_order'] <= 0 && $r['orders'] === []) {
        return '0';
    }
    $html = number_format($r['on_order']) . ' <small class="text-muted">(' . esc(implode(', ', array_column($r['orders'], 'label'))) . ')</small>';
    if ($r['late_since'] !== null) {
        $html .= ' <span class="proj-late">late since ' . esc(OrderSuggestion::dateText($r['late_since'], $today)) . '</span>';
    }

    return $html;
};
?>
<style>
    .proj-actions { margin-left: auto; display: flex; gap: 8px; align-self: center; padding-bottom: 6px; }
    .proj-actions .ts-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border: 1px solid #D9D6CC; border-radius: 8px; background: #fff; color: #1F2617; font-size: 13.5px; font-weight: 500; text-decoration: none; white-space: nowrap; }
    .proj-actions .ts-btn:hover { background: #F2F0EA; color: #1F2617; }
    .proj-filters { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 14px; }
    .proj-filters .ta-item-picker { position: relative; min-width: 260px; }
    .proj-or { color: #5C6152; font-size: 14px; }
    .proj-filters select { width: auto; min-width: 220px; }
    .proj-note { background: #FFF6DB; border: 1px solid #E9D48A; color: #5B4A10; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 14px; }
    .proj-cards { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 12px; }
    @media (max-width: 900px) { .proj-cards { grid-template-columns: 1fr; } }
    .proj-card { background: #fff; border: 1px solid #E4E1D8; border-radius: 12px; padding: 14px 16px; }
    .proj-card h6 { font-size: 13px; color: #5C6152; font-weight: 600; margin: 0 0 6px; }
    .proj-card .big { font-size: 20px; font-weight: 700; color: #1F2617; }
    .proj-card p { margin: 6px 0 0; font-size: 13.5px; color: #3A3F33; }
    .proj-card dl { display: grid; grid-template-columns: auto auto; gap: 2px 12px; margin: 0; font-size: 13.5px; }
    .proj-card dt { font-weight: 400; color: #5C6152; }
    .proj-card dd { margin: 0; font-weight: 600; text-align: right; }
    .proj-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12.5px; font-weight: 600; white-space: nowrap; }
    .proj-badge-red { background: #FBE3E0; color: #9B2C1F; }
    .proj-badge-amber { background: #FCEFD2; color: #8A5A0B; }
    .proj-badge-green { background: #E4EFDF; color: #2F5A27; }
    .proj-badge-grey { background: #EEECE6; color: #5C6152; }
    .proj-late { color: #9B2C1F; font-weight: 600; font-size: 12.5px; }
    .proj-table { width: 100%; font-size: 14px; }
    .proj-table th { font-size: 12.5px; color: #5C6152; font-weight: 600; border-bottom: 1px solid #E4E1D8; padding: 8px 8px; text-align: left; }
    .proj-table td { border-bottom: 1px solid #F0EEE8; padding: 9px 8px; vertical-align: top; }
    .proj-table .num { text-align: right; white-space: nowrap; }
    .proj-why { color: #3A3F33; font-size: 13px; }
    .proj-foot { color: #5C6152; font-size: 13px; margin: 10px 0 0; }
    .proj-method { color: #5C6152; font-size: 13px; margin: 10px 0 0; }
    .proj-empty { color: #5C6152; padding: 24px 0; }
    .proj-how { background: #F7F6F2; border-radius: 10px; padding: 12px 16px; font-size: 13.5px; color: #3A3F33; margin-top: 12px; }
    .proj-how h6 { font-size: 13.5px; font-weight: 700; margin: 0 0 4px; }
    .proj-means { margin: 0; padding-left: 18px; font-size: 14px; }
    .proj-means li { margin-bottom: 4px; }
    .proj-po { margin-top: 10px; }
    .proj-coverage { font-size: 13.5px; color: #1F2617; margin: 10px 0 0; }
    .proj-val-head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
    .proj-val-head h6 { margin: 0; }
    .proj-val-head a { font-size: 13.5px; font-weight: 500; color: #2F5A27; white-space: nowrap; }
    .proj-val-line { font-size: 14.5px; color: #1F2617; margin: 10px 0 12px; }
    .proj-months summary { cursor: pointer; font-size: 13.5px; font-weight: 600; color: #2F5A27; margin-top: 12px; }
</style>

<form method="get" action="<?= esc(site_url('admin/trend-analysis'), 'attr') ?>" class="proj-filters" id="projFilters">
    <input type="hidden" name="tab" value="projection">
    <input type="hidden" name="item" id="taItemValue" value="<?= esc($scope['type'] === 'item' ? (string) $scope['id'] : '', 'attr') ?>">
    <?= $itemPicker() ?>
    <span class="proj-or">or</span>
    <select name="supplier" id="projSupplier" class="form-select" aria-label="Supplier">
        <option value="">All suppliers</option>
        <?php foreach ($projSuppliers as $id => $label): ?>
            <option value="<?= esc((string) $id, 'attr') ?>"<?= in_array($scope['type'], ['supplier', 'none'], true) && (string) $scope['id'] === (string) $id ? ' selected' : '' ?>><?= esc($label) ?></option>
        <?php endforeach; ?>
    </select>
</form>

<?php if ($realSalesNote !== null): ?>
    <div class="proj-note" id="projRealNote" role="note"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= esc($realSalesNote) ?></div>
<?php endif; ?>

<?php // ---- One item: the three cards ---------------------------------------------------------------- ?>
<?php if ($scope['type'] === 'item'): ?>
    <?php $r = $rows[0] ?? null; ?>
    <?php if ($r === null): ?>
        <p class="proj-note" id="projArchived">This item is archived, so it gets no order suggestion.</p>
    <?php else: ?>
        <div class="proj-cards" id="projItemCards">
            <div class="proj-card">
                <h6>Order suggestion · next 3 months</h6>
                <div><?= $badge($r['badge'], $r['label']) ?><?php if (in_array($r['status'], [OrderSuggestion::ORDER_NOW, OrderSuggestion::ORDER_BY], true)): ?> <span class="big"><?= number_format((int) $r['qty']) ?> pcs</span><?php endif; ?></div>
                <p class="proj-why" id="projItemWhy"><?= esc($r['why']) ?></p>
            </div>
            <div class="proj-card">
                <h6>Stock position</h6>
                <div class="big"><?= number_format($r['on_hand'] + $r['on_order']) ?></div>
                <p><?= number_format($r['on_hand']) ?> on hand + <?= $onOrderCell($r) ?> on order</p>
            </div>
            <div class="proj-card">
                <h6>From the latest DSS run (<?= esc($dssRun) ?>)</h6>
                <dl>
                    <dt>Reorder point</dt><dd><?= $r['rop'] > 0 ? number_format($r['rop']) : '—' ?></dd>
                    <dt>Order qty</dt><dd><?= $r['order_qty'] !== null ? number_format($r['order_qty']) : '—' ?></dd>
                    <dt>Safety stock</dt><dd><?= $r['safety_stock'] !== null ? number_format($r['safety_stock']) : '—' ?></dd>
                    <dt>Delivery time</dt><dd><?= esc($plural($r['lead'], 'day')) ?></dd>
                    <dt>Class</dt><dd><?= esc($r['class'] ?? '—') ?></dd>
                </dl>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php // ---- One supplier: the three cards ------------------------------------------------------------ ?>
<?php if (in_array($scope['type'], ['supplier', 'none'], true)): ?>
    <?php $sum = $orders['suppliers'][0] ?? null; ?>
    <div class="proj-cards" id="projSupplierCards">
        <div class="proj-card">
            <h6>Next order to this supplier</h6>
            <?php if ($sum === null): ?>
                <div><?= $badge('grey', 'No active items') ?></div>
            <?php else: ?>
                <div><?= $badge($sum['badge'], $sum['label']) ?></div>
                <p><?= $sum['first_items'] !== [] ? esc($plural(count($sum['first_items']), 'item')) . ' due then' : 'Nothing due in the next 3 months' ?></p>
            <?php endif; ?>
        </div>
        <div class="proj-card">
            <h6>Add to the same order</h6>
            <div class="big"><?= esc($plural(count($sum['add_items'] ?? []), 'item')) ?></div>
            <p>Due within <?= OrderSuggestion::SOON_DAYS ?> days after the first date<?= ($sum['add_items'] ?? []) !== [] ? ': ' . esc(implode(', ', array_column($sum['add_items'], 'name'))) : '' ?>.</p>
        </div>
        <div class="proj-card">
            <h6>Delivery time</h6>
            <div class="big"><?= esc($plural((int) ($sum['lead'] ?? OrderSuggestion::DEFAULT_LEAD_TIME), 'day')) ?></div>
            <p>The supplier's delivery time, as the DSS uses it.</p>
        </div>
    </div>
<?php endif; ?>

<?php // ---- The chart ------------------------------------------------------------------------------- ?>
<div class="chart-card">
    <div class="card-head">
        <div>
            <h6 id="projTitle"><?= esc($projection['title']) ?></h6>
            <p class="card-sub"><?= esc($projection['seriesName']) ?>, with the <?= esc($validation['rangeName']) ?> and the same month last year.</p>
        </div>
    </div>
    <?php if (empty($projection['hasData'])): ?>
        <p class="proj-empty" id="projEmpty"><i class="bi bi-graph-up" aria-hidden="true"></i> Not enough sales history yet to project<?= $scope['type'] === 'item' ? ' for this item' : '' ?>. A month needs at least one complete past year.</p>
    <?php else: ?>
        <div class="chart-fill"><canvas id="projectionChart" aria-label="Projected items sold per month" role="img"></canvas></div>
    <?php endif; ?>
    <?php if (! empty($projection['hasData'])): ?>
        <p class="proj-coverage" id="projCoverage"><?= esc($validation['coverage']) ?></p>
    <?php endif; ?>
    <p class="proj-method" id="projMethod">Method: <?= esc($projection['method']) ?></p>
</div>

<?php // ---- One item: what this means ----------------------------------------------------------------- ?>
<?php if ($scope['type'] === 'item' && isset($r) && $r !== null): ?>
    <?php
    $busiest = $projection['busiest'];
    $next3   = array_slice($projection['months'], 0, 3);
    $next3n  = array_sum(array_map(static fn ($m) => (float) ($m['projection'] ?? 0), $next3));
    ?>
    <div class="chart-card mt-3" id="projMeans">
        <h6>What this means</h6>
        <ul class="proj-means">
            <li id="projBusiest"><?= match (true) {
                $busiest !== null           => 'Busiest month ahead: ' . esc($busiest['name']) . ', about ' . number_format((int) round($busiest['projection'])) . ' sold (past years ' . number_format($busiest['min']) . '–' . number_format($busiest['max']) . ').',
                ! empty($projection['veryFew']) => 'Very few sales expected in the next 12 months (under 1 a month).',
                default                     => 'Not enough sales history yet to project the next 12 months.',
            } ?></li>
            <li><?= esc($next3[0]['short'] . ' – ' . $next3[2]['short']) ?>: about <?= number_format((int) round($next3n)) ?> sold in total.</li>
            <li><?= esc($r['label']) ?>: <?= esc($r['why']) ?></li>
        </ul>
    </div>
<?php endif; ?>

<?php // ---- All items: one row per supplier --------------------------------------------------------- ?>
<?php if ($scope['type'] === 'all'): ?>
    <div class="chart-card mt-3" id="projSuppliersCard">
        <h6>Order suggestions — next 3 months · <?= esc($orders['window_label']) ?></h6>
        <div class="table-responsive">
            <table class="proj-table" id="projSupplierTable">
                <thead><tr><th>Supplier</th><th>Next order by</th><th class="num">Order now</th><th class="num">Later in the next 3 months</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($orders['suppliers'] as $s): ?>
                        <tr data-supplier="<?= esc($s['key'], 'attr') ?>">
                            <td><?= esc($s['name']) ?><?= $s['sample'] ? ' <small class="text-muted">(Sample)</small>' : '' ?></td>
                            <td><?= $badge($s['badge'], $s['label']) ?></td>
                            <td class="num" data-col="now"><?= number_format($s['now']) ?><?= $s['dismissed'] > 0 ? ' <small class="text-muted">· ' . number_format($s['dismissed']) . ' dismissed</small>' : '' ?></td>
                            <td class="num" data-col="later"><?= number_format($s['later']) ?><?= $s['warnings'] > 0 ? ' <small class="text-muted">· ' . esc($plural($s['warnings'], 'order')) . ' may not be enough</small>' : '' ?></td>
                            <td class="num"><a href="<?= esc($supUrl($s['key']), 'attr') ?>">Open supplier ›</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($orders['suppliers'] === []): ?><tr><td colspan="5" class="text-muted">No active items.</td></tr><?php endif; ?>
                </tbody>
                <tfoot>
                    <tr id="projSupplierTotals">
                        <th>Total</th><th></th>
                        <th class="num" data-col="now"><?= number_format(array_sum(array_column($orders['suppliers'], 'now'))) ?></th>
                        <th class="num" data-col="later"><?= number_format(array_sum(array_column($orders['suppliers'], 'later'))) ?></th>
                        <th></th>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?= $restLines() ?>
        <p class="proj-foot"><?= esc(OrderSuggestion::FOOTNOTE) ?></p>
    </div>
<?php endif; ?>

<?php // ---- One supplier: the item table ------------------------------------------------------------- ?>
<?php if (in_array($scope['type'], ['supplier', 'none'], true)): ?>
    <div class="chart-card mt-3" id="projItemsCard">
        <h6>Order suggestions — next 3 months · <?= esc($orders['window_label']) ?></h6>
        <?php if ($listed !== []): ?>
            <div class="table-responsive">
                <table class="proj-table" id="projItemTable">
                    <thead><tr><th>Item</th><th class="num">On hand</th><th class="num">On order</th><th class="num">Reorder point</th><th>Order by</th><th class="num">Qty</th><th>Why</th></tr></thead>
                    <tbody>
                        <?php foreach ($listed as $r): ?>
                            <tr data-item="<?= esc($r['item_id'], 'attr') ?>">
                                <td><?= esc($r['name']) ?></td>
                                <td class="num"><?= number_format($r['on_hand']) ?></td>
                                <td class="num"><?= $onOrderCell($r) ?></td>
                                <td class="num"><?= number_format($r['rop']) ?></td>
                                <td><?= $badge($r['badge'], $r['label']) ?></td>
                                <td class="num"><?= $r['status'] === OrderSuggestion::ORDERED_SHORT ? '—' : number_format((int) $r['qty']) ?></td>
                                <td class="proj-why"><?= esc($r['why']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?= $restLines() ?>
        <p class="proj-foot"><?= esc(OrderSuggestion::FOOTNOTE) ?></p>
        <?php if ($scope['type'] === 'supplier' && ! ($sum['sample'] ?? false)): ?>
            <a class="btn btn-outline-success btn-sm proj-po" id="projCreatePo" href="<?= esc(site_url('admin/procurement-report/po/' . rawurlencode((string) $scope['id'])), 'attr') ?>">Open 'Create PO' for this supplier ›</a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php // ---- Validation: historical backtest + Monte Carlo coverage ------------------------------------ ?>
<div class="chart-card mt-3" id="projValidation">
    <div class="proj-val-head">
        <h6>Validation · <?= esc($scope['label']) ?></h6>
        <?php if ($validation['status'] === 'ok' || $scope['type'] === 'all'): ?>
            <a id="projValidationCsv" href="<?= esc(site_url('admin/trend-analysis/projection/validation/csv') . ($exportQuery !== '' ? '?' . $exportQuery : ''), 'attr') ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export validation CSV<?= $scope['type'] === 'all' ? ' (with every supplier)' : '' ?></a>
        <?php endif; ?>
    </div>
    <?php if ($validation['status'] !== 'ok'): ?>
        <p class="proj-val-line" id="projValidationMessage"><?= esc($validation['message']) ?></p>
    <?php else: ?>
        <p class="proj-val-line" id="projValidationLine"><?= esc($validation['line']) ?></p>
        <div class="table-responsive">
            <table class="proj-table" id="projValidationTable">
                <thead><tr><th>Holdout year</th><th class="num">Months</th><th class="num">MAE (pcs)</th><th class="num">WAPE</th><th class="num">Bias (pcs)</th><th class="num">Last-year MAE</th><th class="num">Last-year WAPE</th><th>Beats last year?</th><th class="num">In 80% range</th><th class="num">In 95% range</th><th class="num">In lowest–highest</th></tr></thead>
                <tbody>
                    <?php foreach ($validation['rows'] as $v): ?>
                        <tr data-holdout="<?= esc($v['label'], 'attr') ?>">
                            <td><?= esc($v['label']) ?></td>
                            <td class="num"><?= $v['months'] ?></td>
                            <td class="num"><?= number_format($v['mae'], 1) ?></td>
                            <td class="num"><?= esc(ProjectionValidation::percent($v['wape'])) ?></td>
                            <td class="num"><?= esc(ProjectionValidation::signed($v['bias'])) ?></td>
                            <td class="num"><?= number_format($v['naive_mae'], 1) ?></td>
                            <td class="num"><?= esc(ProjectionValidation::percent($v['naive_wape'])) ?></td>
                            <td><?= $v['beats'] ? 'Yes' : 'No' ?></td>
                            <td class="num"><?= $v['in80'] ?> of <?= $v['months'] ?></td>
                            <td class="num"><?= $v['in95'] ?> of <?= $v['months'] ?></td>
                            <td class="num"><?= $v['inMinMax'] ?> of <?= $v['months'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="proj-foot">Each holdout year is projected from earlier years only, with the same method as above, then compared with what was really sold. “Last year” is the benchmark: the same month one year earlier. <?= esc(ProjectionValidation::BIAS_NOTE) ?></p>
        <?php if ($validation['supplierNote'] !== null): ?>
            <p class="proj-foot" id="projValidationSupplier"><?= esc($validation['supplierNote']) ?></p>
        <?php endif; ?>
        <details class="proj-months">
            <summary>Month by month</summary>
            <div class="table-responsive">
                <table class="proj-table" id="projValidationMonths">
                    <thead><tr><th>Month</th><th>Base years</th><th class="num">Projected</th><th class="num">Actual</th><th class="num">Actual − projected</th><th class="num">Same month last year</th><th class="num">80% range</th><th class="num">95% range</th><th class="num">Lowest–highest</th></tr></thead>
                    <tbody>
                        <?php foreach ($validation['months'] as $v): ?>
                            <tr>
                                <td><?= esc($v['name']) ?></td>
                                <td><?= esc(implode(', ', $v['years'])) ?></td>
                                <td class="num"><?= number_format($v['projected'], 1) ?></td>
                                <td class="num"><?= number_format($v['actual']) ?></td>
                                <td class="num"><?= esc(ProjectionValidation::signed($v['error'])) ?></td>
                                <td class="num"><?= number_format($v['naive']) ?></td>
                                <td class="num"><?= number_format($v['low80']) ?>–<?= number_format($v['high80']) ?> <?= $v['in80'] ? '✓' : '✗' ?></td>
                                <td class="num"><?= number_format($v['low95']) ?>–<?= number_format($v['high95']) ?> <?= $v['in95'] ? '✓' : '✗' ?></td>
                                <td class="num"><?= number_format($v['min']) ?>–<?= number_format($v['max']) ?> <?= $v['inMinMax'] ? '✓' : '✗' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    <?php endif; ?>
</div>

<div class="proj-how" id="projHow">
    <h6>How this works</h6>
    Each month = the average of the same month in the last 3 complete years (a projection, not AI). Order dates use your reorder point and order quantity from the latest DSS run (<?= esc($dssRun) ?>): stock + what's already on order goes down by the projected sales each day; when it reaches the reorder point, that's the order-by date. The shaded band comes from 1,000 simulated months, each built day by day from random days of that month in the base years; it shows day-to-day variation, not growth or unusual orders.
</div>
