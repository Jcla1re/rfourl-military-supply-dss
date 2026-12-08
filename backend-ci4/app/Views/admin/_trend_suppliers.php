<?php
/**
 * Trend Analysis > Suppliers (B4). Rendered twice by admin/trend_analysis.php: $part = 'actions' (the Export PDF /
 * Export CSV buttons at the end of the tab row) and $part = 'panel' (everything in the tab).
 *
 * @var array  $st   App\Libraries\SupplierTrend::build()
 * @var string $part 'actions' | 'panel'
 */

use App\Libraries\SupplierTrend;

$p    = $st['params'];
$w    = $st['window'];
$g    = $st['group'];
$json = static fn ($v): string => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

if (($part ?? 'panel') === 'actions'): ?>
    <div class="ts-actions">
        <a class="ts-btn" id="tsExportPdf" href="<?= esc(SupplierTrend::exportUrl('pdf', $p), 'attr') ?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Export PDF</a>
        <a class="ts-btn" id="tsExportCsv" href="<?= esc(SupplierTrend::exportUrl('csv', $p), 'attr') ?>"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export CSV</a>
    </div>
<?php return; endif;

$peso    = static fn (int $cents): string => esc(SupplierTrend::peso($cents));
$plain   = static fn (int $cents): string => number_format($cents / 100, 2);
$badges  = static fn (array $s): string => ($s['sample'] ? ' <span class="ts-badge">Sample</span>' : '') . ($s['archived'] ? ' <span class="ts-archived">(archived)</span>' : '');
$cmp     = $st['compare'];
$total   = $st['total'];
$single  = $st['single'];
$changeChip = static function (array $c): string {
    return match ($c['kind']) {
        'up'    => '<span class="ts-up">&#9650; ' . $c['pct'] . '%</span>',
        'down'  => '<span class="ts-down">&#9660; ' . abs($c['pct']) . '%</span>',
        'flat'  => '<span>0%</span>',
        'new'   => '<span class="ts-new">New</span>',
        default => '<span>&mdash;</span>',
    };
};
// Real sales only, over the days with real data in both periods ("vs Jan 1 – Jul 29, 2025 (real data only)").
$cmpText = $cmp['text'] . ($st['sample']['on'] && ! $cmp['real_only'] ? ' (real only)' : '');
$latest  = ['group' => $g, 'end' => '', 'supplier' => $p['supplier']];
$sp      = $st['sample'];   // the SAMPLE purchase history (prepared by the researchers): always shown apart from real purchases
$spOn    = $sp['on'];
$spLegend = static fn (): string => '<span class="ts-sp-legend"><i class="ts-sw ts-hatch" style="--c: #5C6152"></i>' . esc($sp['legend']) . ' <span class="ts-badge">Sample</span></span>';
// The stock check: always over the whole sample period, never the window (null when no sample is shown).
$spStock = static fn (): string => $sp['stock_text'] !== null ? '<p class="ts-note" id="tsSampleStock">' . esc($sp['stock_text']) . '</p>' : '';
// The sample sales' legend entry (hatched, on the sales chart).
$ssLegend = static fn (): string => '<span class="ts-sp-legend"><i class="ts-sw ts-hatch" style="--c: #5C6152"></i>' . esc($sp['sales_legend']) . ' <span class="ts-badge">Sample</span></span>';
// Single view: does this supplier have sample purchases / sample sales in the window? Empty window: nothing at all.
$singleSp    = $single !== null && $spOn && $single['orders_sp'] > 0;
$singleSs    = $single !== null && $spOn && $single['units_ss'] > 0;
$singleEmpty = $single !== null && $single['units'] === 0 && $single['cents'] === 0 && $single['orders'] === 0 && $single['orders_sp'] === 0 && $single['units_ss'] === 0;
// Real purchases against the Purchases Journal, over the official dates only (the Journal still lists the test orders).
$reconcile = static fn (): string => '<p class="ts-note" id="tsReconcile">' . ($st['journal_match'] ? esc($st['journal_text']) : '<strong>' . esc($st['journal_text']) . '</strong>') . '</p>';
// "Light bars = ...": the gap (no data) or, without a sample, the periods before the first real order.
$lightText = static fn (): string => $spOn || $st['shade_text'] !== $st['no_orders']
    ? esc(lcfirst($st['shade_text']))
    : 'no orders recorded yet in that period (' . ($st['orders_start'] !== null ? 'orders start ' . esc((new DateTimeImmutable($st['orders_start']))->format('M j, Y')) : 'no orders recorded yet') . ')';
?>
<style>
    .ts-actions { margin-left: auto; display: flex; gap: 8px; align-self: center; padding-bottom: 6px; }
    .ts-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border: 1px solid #D9D6CC; border-radius: 8px; background: #fff; color: #1F2617; font-size: 13.5px; font-weight: 500; text-decoration: none; white-space: nowrap; }
    .ts-btn:hover { background: #F2F0EA; color: #1F2617; }
    .ts-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 14px; }
    .ts-seg { display: inline-flex; background: #fff; border: 1px solid #D9D6CC; border-radius: 10px; padding: 3px; }
    .ts-seg a { padding: 6px 14px; border-radius: 7px; font-size: 14px; color: #3A3F33; text-decoration: none; }
    .ts-seg a.active { background: #E4EFDF; color: #2F5A27; font-weight: 600; }
    .ts-nav { display: inline-flex; align-items: center; gap: 4px; background: #fff; border: 1px solid #D9D6CC; border-radius: 10px; padding: 4px 6px; min-width: 240px; justify-content: space-between; }
    .ts-nav a, .ts-nav span.off { padding: 2px 10px; color: #3A3F33; text-decoration: none; font-size: 15px; }
    .ts-nav span.off { color: #C9C6BC; cursor: not-allowed; }
    .ts-nav strong { font-size: 14px; font-weight: 600; white-space: nowrap; }
    .ts-hint { font-size: 12px; color: #8A8D80; }
    .ts-latest { font-size: 13px; color: #2F5A27; text-decoration: underline; }
    .ts-select { min-width: 210px; max-width: 280px; }
    .ts-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-bottom: 14px; }
    .ts-card { background: #fff; border: 1px solid #E2E0D8; border-radius: 12px; padding: 14px 16px; }
    .ts-card .label { font-size: 12.5px; color: #5C6152; }
    .ts-card .value { font-size: 22px; font-weight: 700; color: #1F2617; margin: 4px 0 2px; font-variant-numeric: tabular-nums; }
    .ts-card .value.text { font-size: 17px; }
    .ts-card .sub { font-size: 12px; color: #5C6152; }
    .ts-up { color: #2F7A27; font-weight: 600; }
    .ts-down { color: #B42318; font-weight: 600; }
    .ts-new { display: inline-block; padding: 0 7px; border-radius: 999px; background: #E4EFDF; color: #2F5A27; font-weight: 600; font-size: 11.5px; }
    .ts-chart { background: #fff; border: 1px solid #E2E0D8; border-radius: 12px; padding: 16px 18px; margin-bottom: 14px; }
    .ts-chart h6 { font-size: 13.5px; font-weight: 700; margin: 0 0 2px; color: #1F2617; }
    .ts-chart h6 span { font-weight: 400; color: #5C6152; }
    .ts-cap { font-size: 12.5px; color: #3A3F33; margin: 0 0 8px; }
    .ts-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: 12.5px; margin-bottom: 6px; }
    .ts-legend span { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
    .ts-sw { display: inline-block; width: 10px; height: 10px; border-radius: 2px; flex: none; }
    .ts-badge { display: inline-block; padding: 0 7px; border-radius: 999px; background: #FBEFC9; color: #7A5A0B; font-size: 11px; font-weight: 600; border: 1px solid #EED89A; }
    .ts-archived { color: #8A8D80; font-size: 12px; }
    .ts-canvas { position: relative; height: 270px; }
    .ts-note { font-size: 12px; color: #5C6152; margin: 8px 0 0; }
    .ts-table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
    .ts-table th { background: #F2F0EA; font-size: 11px; letter-spacing: .03em; text-transform: uppercase; color: #3A3F33; padding: 9px 10px; text-align: left; vertical-align: bottom; }
    .ts-table td { padding: 9px 10px; border-bottom: 1px solid #EEECE5; font-variant-numeric: tabular-nums; }
    .ts-table .num { text-align: right; }
    .ts-table .name { white-space: nowrap; }
    .ts-table tr.ts-total td { font-weight: 700; border-bottom: 0; }
    .ts-scroll { overflow-x: auto; }
    .ts-hatch { background: repeating-linear-gradient(135deg, var(--c) 0 1.5px, color-mix(in srgb, var(--c) 30%, #fff) 1.5px 4px); outline: 1px solid var(--c); outline-offset: -1px; }
    .ts-sp-legend { color: #5C6152; }
    .ts-card .ts-sp { margin-top: 2px; font-size: 13px; color: #3A3F33; font-variant-numeric: tabular-nums; }
    .ts-card .value small { font-size: 12px; font-weight: 500; color: #5C6152; }
    .ts-sp-note { font-size: 12px; color: #5C3D0B; background: #FDF6E3; border: 1px solid #EED89A; border-radius: 8px; padding: 6px 10px; margin: 8px 0 0; }
    .ts-stale { font-size: 12px; color: #7A5A0B; background: #FBEFC9; border: 1px solid #EED89A; border-radius: 8px; padding: 6px 10px; margin: 0 0 8px; }
    .ts-table td.sp, .ts-table th.sp { background: #FDFBF4; }
    .ts-table tr.ts-group th { text-align: center; font-size: 11px; padding: 6px 10px; border-bottom: 1px solid #E2E0D8; }
    .ts-table tr.ts-group th.ts-group-real { background: #E4EFDF; color: #2F5A27; }
    .ts-table tr.ts-group th.ts-group-sp { background: #FBEFC9; color: #7A5A0B; }
</style>

<div class="ts-controls">
    <div class="ts-seg" role="group" aria-label="Group by">
        <?php foreach (SupplierTrend::GROUP_LABELS as $key => $label): ?>
            <a href="<?= esc(SupplierTrend::pageUrl(['group' => $key, 'end' => '', 'supplier' => $p['supplier']]), 'attr') ?>" class="<?= $g === $key ? 'active' : '' ?>"<?= $g === $key ? ' aria-current="true"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="ts-nav">
        <?php if ($w['can_prev']): ?>
            <a href="<?= esc(SupplierTrend::pageUrl(['end' => $w['prev_end']] + $p), 'attr') ?>" aria-label="Earlier window" id="tsPrev">&lsaquo;</a>
        <?php else: ?>
            <span class="off" aria-disabled="true" id="tsPrev">&lsaquo;</span>
        <?php endif; ?>
        <strong id="tsWindow"><?= esc($w['label']) ?></strong>
        <?php if ($w['can_next']): ?>
            <a href="<?= esc(SupplierTrend::pageUrl(['end' => $w['next_end']] + $p), 'attr') ?>" aria-label="Later window" id="tsNext">&rsaquo;</a>
        <?php else: ?>
            <span class="off" aria-disabled="true" id="tsNext">&rsaquo;</span>
        <?php endif; ?>
    </div>
    <span class="ts-hint"><?= esc(SupplierTrend::WINDOW_TEXT[$g]) ?></span>
    <a class="ts-latest" href="<?= esc(SupplierTrend::pageUrl($latest), 'attr') ?>">Latest</a>
    <form method="get" action="<?= esc(site_url('admin/trend-analysis'), 'attr') ?>" class="m-0">
        <input type="hidden" name="tab" value="suppliers">
        <input type="hidden" name="group" value="<?= esc($g, 'attr') ?>">
        <?php if ($p['end'] !== ''): ?><input type="hidden" name="end" value="<?= esc($p['end'], 'attr') ?>"><?php endif; ?>
        <select name="supplier" class="form-select ts-select" aria-label="Supplier" onchange="this.form.submit()">
            <option value="all"<?= $p['supplier'] === 'all' ? ' selected' : '' ?>>All suppliers</option>
            <?php foreach ($st['options'] as $id => $label): ?>
                <option value="<?= esc((string) $id, 'attr') ?>"<?= $p['supplier'] === (string) $id ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<?php if ($single === null): ?>
    <div class="ts-cards">
        <div class="ts-card" id="tsCardSales">
            <div class="label"><?= $g === 'y' ? 'Sales, all years' : 'Sales in this window' ?></div>
            <div class="value"><?= $peso($total['cents']) ?><?= $spOn ? ' <small>real</small>' : '' ?></div>
            <?php if ($spOn && $total['units_ss'] > 0): ?><div class="ts-sp" id="tsCardSampleSold">&middot; <?= $peso($total['cents_ss']) ?> sample <span class="ts-badge">Sample</span></div><?php endif; ?>
            <div class="sub" id="tsCardSalesChange"><?= $cmp['cur_label'] !== '' ? esc($cmp['cur_label']) . ': ' : '' ?><?= $changeChip($total['change']) ?> <?= esc($cmpText) ?></div>
        </div>
        <div class="ts-card" id="tsCardPurchases">
            <div class="label">Purchases received</div>
            <?php if ($spOn): ?>
                <div class="value"><?= $peso($total['cents_in']) ?> <small>real</small></div>
                <?php if ($total['orders_sp'] > 0): ?><div class="ts-sp" id="tsCardSample">&middot; <?= $peso($total['cents_sp']) ?> sample <span class="ts-badge">Sample</span></div><?php endif; ?>
                <div class="sub">Real and sample are never added together. <?= esc($st['orders_start'] !== null ? 'Real records start ' . (new DateTimeImmutable($st['orders_start']))->format('M j, Y') . '.' : 'No real orders recorded yet.') ?></div>
            <?php else: ?>
                <div class="value"><?= $peso($total['cents_in']) ?></div>
                <div class="sub"><?= esc($st['no_orders']) ?></div>
            <?php endif; ?>
        </div>
        <div class="ts-card" id="tsCardTop">
            <div class="label">Top supplier</div>
            <?php if ($st['top'] !== null): ?>
                <div class="value text" id="tsTopName"><?= esc($st['top']['name']) ?><?= $st['top']['from_sample'] ? ' (Sample)' : '' ?><?= $badges($st['top']) ?></div>
                <div class="sub"><?= (int) round((float) $st['top']['share']) ?>% of <?= $st['top']['from_sample'] ? 'sample sales (no real sales in this window)' : 'sales' ?></div>
            <?php else: ?>
                <div class="value text">&mdash;</div>
                <div class="sub">No sales in this window</div>
            <?php endif; ?>
        </div>
        <?php if ($st['none_cents'] > 0): ?>
            <div class="ts-card" id="tsCardNone">
                <div class="label">No main supplier</div>
                <div class="value"><?= $peso($st['none_cents']) ?></div>
                <div class="sub">Sales of items with no main supplier set</div>
            </div>
        <?php endif; ?>
    </div>

    <div class="ts-chart">
        <h6>Sales by supplier <span>&middot; <?= esc($w['label']) ?></span></h6>
        <p class="ts-cap" id="tsSalesCaption"><?= esc($sp['sales_caption']) ?></p>
        <div class="ts-legend" id="tsSalesLegend">
            <?php $legend = []; foreach (array_merge($st['sales_series'], $st['sales_ss_series']) as $s) { $legend[$s['key']] ??= $s; } // each supplier once ?>
            <?php foreach ($legend as $s): ?>
                <span><i class="ts-sw" style="background: <?= esc($s['color'], 'attr') ?>"></i><?= esc($s['name']) ?><?= $badges($s) ?></span>
            <?php endforeach; ?>
            <?php if ($spOn && $st['sales_ss_series'] !== []): ?><?= $ssLegend() ?><?php endif; ?>
        </div>
        <div class="ts-canvas"><canvas id="tsSalesChart" role="img" aria-label="Sales by supplier per period<?= $spOn ? ', real and sample' : '' ?>"></canvas></div>
        <?php if ($st['sales_shade_runs'] !== []): ?><p class="ts-note" id="tsSalesShadeNote">Shaded: <?= esc($st['sales_shade_text']) ?>.</p><?php endif; ?>
    </div>

    <div class="ts-chart">
        <h6>Purchases received by supplier <span>&middot; <?= esc($w['label']) ?></span></h6>
        <p class="ts-cap" id="tsBuyCaption"><?= esc($sp['caption']) ?></p>
        <?php if ($sp['stale']): ?><p class="ts-stale" id="tsSampleStale"><?= esc($sp['stale_text']) ?></p><?php endif; ?>
        <div class="ts-legend" id="tsBuyLegend">
            <?php $legend = []; foreach (array_merge($st['buy_series'], $st['buy_sp_series']) as $s) { $legend[$s['key']] ??= $s; } // each supplier once ?>
            <?php foreach ($legend as $s): ?>
                <span><i class="ts-sw" style="background: <?= esc($s['color'], 'attr') ?>"></i><?= esc($s['name']) ?><?= $badges($s) ?></span>
            <?php endforeach; ?>
            <?php if ($spOn && $st['buy_sp_series'] !== []): ?><?= $spLegend() ?><?php endif; ?>
        </div>
        <div class="ts-canvas"><canvas id="tsBuyChart" role="img" aria-label="Purchases received by supplier per period<?= $spOn ? ', real and sample' : '' ?>"></canvas></div>
        <?php if ($st['shade_runs'] !== []): ?><p class="ts-note" id="tsBuyShadeNote">Shaded: <?= ucfirst($lightText()) ?>.</p><?php endif; ?>
        <?php if ($spOn): ?><p class="ts-sp-note" id="tsSampleNote"><?= esc($sp['note']) ?></p><?php endif; ?>
        <?= $spStock() ?>
        <?= $reconcile() ?>
    </div>

    <div class="ts-chart">
        <h6>Suppliers ranked by sales <span>&middot; <?= esc($w['label']) ?></span></h6>
        <div class="ts-scroll">
            <table class="ts-table" id="tsTable">
                <thead>
                    <?php if ($spOn): ?>
                        <tr class="ts-group" id="tsTableGroups">
                            <th></th>
                            <th colspan="8" class="ts-group-real"><?= esc($st['real_group']) ?></th>
                            <th colspan="5" class="sp ts-group-sp">Sample (prepared by the researchers)</th>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <th>Supplier</th>
                        <th class="num">Units sold</th>
                        <th class="num">Sales (₱)</th>
                        <th class="num">Share</th>
                        <th class="num" id="tsVsHeader"><?= esc($st['vs_header']) ?></th>
                        <th class="num">Units received</th>
                        <th class="num">Purchases received (₱)</th>
                        <th class="num">Orders received</th>
                        <th>Last received</th>
                        <?php if ($spOn): ?>
                            <th class="num sp">Units sold</th>
                            <th class="num sp">Sales (₱)</th>
                            <th class="num sp">Units received</th>
                            <th class="num sp">Purchases received (₱)</th>
                            <th class="num sp">Receipts</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($st['table'] as $r): ?>
                        <tr>
                            <td class="name"><i class="ts-sw" style="background: <?= esc($r['color'], 'attr') ?>"></i> <?= esc($r['name']) ?><?= $badges($r) ?></td>
                            <td class="num"><?= $r['units'] > 0 ? number_format($r['units']) : '&mdash;' ?></td>
                            <td class="num"><?= $r['cents'] !== 0 ? $plain($r['cents']) : '&mdash;' ?></td>
                            <td class="num"><?= $r['share'] !== null && $r['cents'] !== 0 ? (int) round($r['share']) . '%' : '&mdash;' ?></td>
                            <td class="num"><?= $r['change']['kind'] === 'new' ? '<span class="ts-new">New</span>' : esc(SupplierTrend::changeText($r['change'])) ?></td>
                            <td class="num"><?= $r['orders'] > 0 ? number_format($r['units_in']) : '&mdash;' ?></td>
                            <td class="num"><?= $r['orders'] > 0 ? $plain($r['cents_in']) : '&mdash;' ?></td>
                            <td class="num"><?= $r['orders'] > 0 ? $r['orders'] : '&mdash;' ?></td>
                            <td class="name"><?= $r['last'] !== null ? esc((new DateTimeImmutable($r['last']))->format('M j, Y')) : '&mdash;' ?></td>
                            <?php if ($spOn): ?>
                                <td class="num sp"><?= $r['units_ss'] > 0 ? number_format($r['units_ss']) : '&mdash;' ?></td>
                                <td class="num sp"><?= $r['units_ss'] > 0 ? $plain($r['cents_ss']) : '&mdash;' ?></td>
                                <td class="num sp"><?= $r['orders_sp'] > 0 ? number_format($r['units_sp']) : '&mdash;' ?></td>
                                <td class="num sp"><?= $r['orders_sp'] > 0 ? $plain($r['cents_sp']) : '&mdash;' ?></td>
                                <td class="num sp"><?= $r['orders_sp'] > 0 ? $r['orders_sp'] : '&mdash;' ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($st['table'] === []): ?>
                        <tr><td colspan="<?= $spOn ? 14 : 9 ?>" class="text-center py-4 ts-hint">No sales or purchases in this window.</td></tr>
                    <?php endif; ?>
                    <tr class="ts-total">
                        <td>Total</td>
                        <td class="num"><?= number_format($total['units']) ?></td>
                        <td class="num"><?= $plain($total['cents']) ?></td>
                        <td class="num"><?= $total['cents'] > 0 ? '100%' : '&mdash;' ?></td>
                        <td class="num"><?= $total['change']['kind'] === 'new' ? '<span class="ts-new">New</span>' : esc(SupplierTrend::changeText($total['change'])) ?></td>
                        <td class="num"><?= number_format($total['units_in']) ?></td>
                        <td class="num"><?= $plain($total['cents_in']) ?></td>
                        <td class="num"><?= $total['orders'] ?></td>
                        <td></td>
                        <?php if ($spOn): ?>
                            <td class="num sp" id="tsTotalSampleUnitsSold"><?= number_format($total['units_ss']) ?></td>
                            <td class="num sp" id="tsTotalSampleSold"><?= $plain($total['cents_ss']) ?></td>
                            <td class="num sp" id="tsTotalSampleUnits"><?= number_format($total['units_sp']) ?></td>
                            <td class="num sp" id="tsTotalSample"><?= $plain($total['cents_sp']) ?></td>
                            <td class="num sp"><?= $total['orders_sp'] ?></td>
                        <?php endif; ?>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php // The VS column's dates, once under the table (the same line as the PDF's), so the narrow header stays one line. ?>
        <p class="ts-note" id="tsVsNote"><?= esc($st['vs_note']) ?>.</p>
        <p class="ts-note"><?= esc(SupplierTrend::FOOTNOTE) ?> <a href="<?= esc(site_url('admin/procurement-report') . '?tab=suppliers', 'attr') ?>">Procurement Report &rsaquo; Suppliers</a>.</p>
    </div>
<?php else: ?>
    <div class="ts-chart">
        <h6><?= esc($single['name']) ?> &middot; sales vs purchases received<?= $badges($single) ?> <span>&middot; <?= esc($w['label']) ?></span></h6>
        <p class="ts-cap">Sales of items whose main supplier is <?= esc($single['name']) ?>, next to orders received from them.<?= $spOn ? ' ' . esc($sp['caption']) : '' ?></p>
        <?php if ($sp['stale']): ?><p class="ts-stale" id="tsSampleStale"><?= esc($sp['stale_text']) ?></p><?php endif; ?>
        <div class="ts-legend">
            <span><i class="ts-sw" style="background: <?= SupplierTrend::SALES_COLOR ?>"></i>Sales<?= $spOn ? ' (real)' : '' ?></span>
            <?php if ($singleSs): ?><span class="ts-sp-legend"><i class="ts-sw ts-hatch" style="--c: <?= SupplierTrend::SALES_COLOR ?>"></i><?= esc($sp['sales_legend']) ?> <span class="ts-badge">Sample</span></span><?php endif; ?>
            <span><i class="ts-sw" style="background: <?= SupplierTrend::PURCHASES_COLOR ?>"></i>Purchases received<?= $spOn ? ' (real)' : '' ?></span>
            <?php if ($singleSp): ?><span class="ts-sp-legend"><i class="ts-sw ts-hatch" style="--c: <?= SupplierTrend::PURCHASES_COLOR ?>"></i><?= esc($sp['legend']) ?> <span class="ts-badge">Sample</span></span><?php endif; ?>
        </div>
        <div class="ts-canvas"><canvas id="tsSingleChart" role="img" aria-label="Sales vs purchases received per period"></canvas></div>
        <?php if ($spOn): ?>
            <?php if ($singleSs): ?><p class="ts-note" id="tsSingleSales">Sales in this window: <?= $peso($single['cents']) ?> real &middot; <?= $peso($single['cents_ss']) ?> sample <span class="ts-badge">Sample</span></p><?php endif; ?>
            <p class="ts-note" id="tsSingleTotals">Purchases received in this window: <?= $peso($single['cents_in']) ?> real<?php if ($singleSp): ?> &middot; <?= $peso($single['cents_sp']) ?> sample <span class="ts-badge">Sample</span><?php endif; ?></p>
            <p class="ts-sp-note" id="tsSampleNote"><?= esc($sp['note']) ?></p>
            <?= $spStock() ?>
        <?php endif; ?>
        <?php if (in_array(true, $st['shaded'], true)): ?>
            <p class="ts-note">Light bars = <?= $lightText() ?>.</p>
        <?php endif; ?>
        <?= $reconcile() ?>
        <p class="ts-note"><?= esc(SupplierTrend::FOOTNOTE) ?> <a href="<?= esc(site_url('admin/procurement-report') . '?tab=suppliers', 'attr') ?>">Procurement Report &rsaquo; Suppliers</a>.</p>
    </div>
<?php endif; ?>

<script>
(function () {
    const TS = <?= $json([
        'labels'     => array_column($st['periods'], 'short'),
        'titles'     => array_column($st['periods'], 'label'),
        'soFar'      => $st['so_far_index'],
        'shadeUntil' => $st['shade_until'],
        'shadeFrom'  => $st['shade_from'],
        'shadeText'  => $st['shade_label'],
        'shadeRuns'  => $st['shade_runs'],
        'salesShadeRuns' => $st['sales_shade_runs'],
        'salesShadeText' => $st['sales_shade_label'],
        'sales'      => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['sales_series']),
        'salesSs'    => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['sales_ss_series']),
        'buy'        => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['buy_series']),
        'buySp'      => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['buy_sp_series']),
        'single'     => $single === null ? null : ['sales' => $single['sales'], 'salesSs' => $singleSs ? $single['sales_ss'] : null, 'purchases' => $single['purchases'], 'purchasesSp' => $singleSp ? $single['purchases_sp'] : null, 'spOn' => $spOn, 'empty' => $singleEmpty],
        'emptyText'  => 'No sales or purchases in this window',
        'minAxis'    => SupplierTrend::MIN_AXIS,
        'colors'     => ['sales' => SupplierTrend::SALES_COLOR, 'buy' => SupplierTrend::PURCHASES_COLOR, 'placeholder' => SupplierTrend::PLACEHOLDER_COLOR],
    ]) ?>;
    if (typeof Chart === 'undefined') return;
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const full = v => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const short = v => v >= 1e6 ? '₱' + +(v / 1e6).toFixed(1) + 'M' : v >= 1000 ? '₱' + +(v / 1000).toFixed(1) + 'k' : '₱' + v;

    // Periods with no data (the gap after the official history / the sample, or before the first order): shaded, a short
    // label in the middle only when it fits (the full sentence is in the note under the chart).
    const shade = {
        id: 'tsShade',
        beforeDatasetsDraw(chart, args, opts) {
            if (!opts || !opts.runs || !opts.runs.length) return;
            const { ctx, chartArea: a, scales: { x } } = chart;
            const n = chart.data.labels.length;
            ctx.save();
            opts.runs.forEach(([from, until]) => {
                const left = from <= 0 ? a.left : (x.getPixelForValue(from - 1) + x.getPixelForValue(from)) / 2;
                const right = until >= n - 1 ? a.right : (x.getPixelForValue(until) + x.getPixelForValue(until + 1)) / 2;
                ctx.fillStyle = '#F2F0EA';
                ctx.fillRect(left, a.top, right - left, a.bottom - a.top);
                ctx.fillStyle = '#8A8D80';
                ctx.font = '12px Poppins, sans-serif';
                ctx.textAlign = 'center';
                if (opts.text && ctx.measureText(opts.text).width <= right - left - 8) {
                    ctx.fillText(opts.text, (left + right) / 2, (a.top + a.bottom) / 2);
                }
            });
            ctx.restore();
        }
    };
    // Sample purchase bars: the supplier's colour, lighter and hatched.
    const hatch = color => {
        const c = document.createElement('canvas');
        c.width = c.height = 8;
        const g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, 8, 8);
        g.globalAlpha = 0.3;
        g.fillStyle = color;
        g.fillRect(0, 0, 8, 8);
        g.globalAlpha = 1;
        g.strokeStyle = color;
        g.lineWidth = 1.5;
        g.beginPath();
        g.moveTo(0, 8); g.lineTo(8, 0);
        g.moveTo(-2, 2); g.lineTo(2, -2);
        g.moveTo(6, 10); g.lineTo(10, 6);
        g.stroke();
        return g.createPattern(c, 'repeat');
    };
    // A window with no sales and no purchases at all: say so in the middle of the chart.
    const empty = {
        id: 'tsEmpty',
        afterDraw(chart, args, opts) {
            if (!opts || !opts.on) return;
            const { ctx, chartArea: a } = chart;
            ctx.save();
            ctx.fillStyle = '#5C6152';
            ctx.font = '13px Poppins, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(opts.text, (a.left + a.right) / 2, a.top + (a.bottom - a.top) * 0.4);
            ctx.restore();
        }
    };
    // "so far" over the period still running.
    const soFar = {
        id: 'tsSoFar',
        afterDraw(chart, args, opts) {
            if (!opts || opts.index < 0) return;
            const { ctx, chartArea: a, scales: { x } } = chart;
            ctx.save();
            ctx.fillStyle = '#8A8D80';
            ctx.font = '11px Poppins, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('so far', x.getPixelForValue(opts.index), a.top - 4);
            ctx.restore();
        }
    };
    const base = (stacked, extra) => ({
        maintainAspectRatio: false,
        animation: reduce ? false : { duration: 600 },
        layout: { padding: { top: 14 } },
        interaction: { mode: 'index', intersect: false },
        plugins: Object.assign({
            legend: { display: false },
            tooltip: {
                callbacks: {
                    title: items => TS.titles[items[0].dataIndex] + (items[0].dataIndex === TS.soFar ? ' (so far)' : ''),
                    label: c => c.raw === null ? null : `${c.dataset.label}: ${full(c.raw)}`
                }
            },
            tsSoFar: { index: TS.soFar }
        }, extra || {}),
        scales: {
            x: { stacked, grid: { display: false } },
            y: { stacked, beginAtZero: true, suggestedMax: TS.minAxis, grid: { color: '#EEECE5' }, ticks: { callback: short, maxTicksLimit: 6 } }
        }
    });
    const stackedSets = list => list.map(s => ({ label: s.name, data: s.values, backgroundColor: s.color, borderWidth: 0, maxBarThickness: 56 }));
    const sampleSets = list => list.map(s => ({ label: s.name + ' (sample)', data: s.values, backgroundColor: hatch(s.color), borderColor: s.color, borderWidth: 1, maxBarThickness: 56 }));

    document.fonts.load('600 12px Poppins').catch(() => {}).finally(() => {
        Chart.defaults.font.family = "'Poppins', sans-serif";
        Chart.defaults.color = '#5C6152';
        const salesEl = document.getElementById('tsSalesChart');
        if (salesEl) {
            new Chart(salesEl, { type: 'bar', data: { labels: TS.labels, datasets: stackedSets(TS.sales).concat(sampleSets(TS.salesSs)) },
                options: base(true, { tsShade: { runs: TS.salesShadeRuns, text: TS.salesShadeText } }), plugins: [shade, soFar] });
        }
        const buyEl = document.getElementById('tsBuyChart');
        if (buyEl) {
            new Chart(buyEl, { type: 'bar', data: { labels: TS.labels, datasets: stackedSets(TS.buy).concat(sampleSets(TS.buySp)) },
                options: base(true, { tsShade: { runs: TS.shadeRuns, text: TS.shadeText } }), plugins: [shade, soFar] });
        }
        const oneEl = document.getElementById('tsSingleChart');
        if (oneEl && TS.single) {
            const sp = TS.single.purchasesSp;
            const ss = TS.single.salesSs;
            const top = Math.max(TS.minAxis, ...TS.single.sales.map((v, i) => (v || 0) + (ss ? ss[i] || 0 : 0)), ...TS.single.purchases.map((v, i) => (v || 0) + (sp ? sp[i] || 0 : 0)));
            const stub = top * 0.012; // the thin light bar for a period with no orders recorded yet (axis at least TS.minAxis)
            const buys = TS.single.purchases.map(v => v === null ? stub : v);
            const opts = base(false);
            // Sales in one stack, real + sample purchases in another (never one number: the tooltip shows each).
            opts.scales.x.stacked = true;
            opts.scales.y.stacked = true;
            opts.plugins.tooltip.callbacks.label = c => c.datasetIndex === 1 && TS.single.purchases[c.dataIndex] === null
                ? 'Purchases received: no purchase records' : (c.raw === null ? null : `${c.dataset.label}: ${full(c.raw)}`);
            const sets = [
                { label: TS.single.spOn ? 'Sales (real)' : 'Sales', data: TS.single.sales, backgroundColor: TS.colors.sales, borderWidth: 0, maxBarThickness: 28, stack: 's' },
                { label: TS.single.spOn ? 'Purchases received (real)' : 'Purchases received', data: buys, backgroundColor: TS.single.purchases.map(v => v === null ? TS.colors.placeholder : TS.colors.buy), borderWidth: 0, maxBarThickness: 28, stack: 'p' }
            ];
            if (ss) {
                sets.push({ label: 'Sales (sample)', data: ss, backgroundColor: hatch(TS.colors.sales), borderColor: TS.colors.sales, borderWidth: 1, maxBarThickness: 28, stack: 's' });
            }
            if (sp) {
                sets.push({ label: 'Purchases received (sample)', data: sp, backgroundColor: hatch(TS.colors.buy), borderColor: TS.colors.buy, borderWidth: 1, maxBarThickness: 28, stack: 'p' });
            }
            new Chart(oneEl, {
                type: 'bar',
                data: { labels: TS.labels, datasets: sets },
                options: Object.assign(opts, { plugins: Object.assign(opts.plugins, { tsEmpty: { on: TS.single.empty, text: TS.emptyText } }) }),
                plugins: [soFar, empty]
            });
        }
    });
})();
</script>
