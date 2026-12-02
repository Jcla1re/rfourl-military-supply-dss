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
$cmpText = 'vs ' . $cmp['label'] . ($cmp['same_days'] ? ' (same days)' : '');
$latest  = ['group' => $g, 'end' => '', 'supplier' => $p['supplier']];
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
    .ts-table th small { display: block; text-transform: none; letter-spacing: 0; font-weight: 400; color: #8A8D80; }
    .ts-table td { padding: 9px 10px; border-bottom: 1px solid #EEECE5; font-variant-numeric: tabular-nums; }
    .ts-table .num { text-align: right; }
    .ts-table .name { white-space: nowrap; }
    .ts-table tr.ts-total td { font-weight: 700; border-bottom: 0; }
    .ts-scroll { overflow-x: auto; }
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
            <div class="value"><?= $peso($total['cents']) ?></div>
            <div class="sub"><?= $g === 'y' ? esc($cmp['cur_label']) . ': ' : '' ?><?= $changeChip($total['change']) ?> <?= esc($cmpText) ?></div>
        </div>
        <div class="ts-card" id="tsCardPurchases">
            <div class="label">Purchases received</div>
            <div class="value"><?= $peso($total['cents_in']) ?></div>
            <div class="sub"><?= esc($st['no_orders']) ?></div>
        </div>
        <div class="ts-card" id="tsCardTop">
            <div class="label">Top supplier</div>
            <?php if ($st['top'] !== null): ?>
                <div class="value text"><?= esc($st['top']['name']) ?><?= $badges($st['top']) ?></div>
                <div class="sub"><?= (int) round($st['top']['share']) ?>% of sales</div>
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
        <p class="ts-cap"><?= esc(SupplierTrend::SALES_CAPTION) ?></p>
        <div class="ts-legend" id="tsSalesLegend">
            <?php foreach ($st['sales_series'] as $s): ?>
                <span><i class="ts-sw" style="background: <?= esc($s['color'], 'attr') ?>"></i><?= esc($s['name']) ?><?= $badges($s) ?></span>
            <?php endforeach; ?>
        </div>
        <div class="ts-canvas"><canvas id="tsSalesChart" role="img" aria-label="Sales by supplier per period"></canvas></div>
    </div>

    <div class="ts-chart">
        <h6>Purchases received by supplier <span>&middot; <?= esc($w['label']) ?></span></h6>
        <p class="ts-cap"><?= esc(SupplierTrend::PURCHASES_CAPTION) ?></p>
        <div class="ts-legend" id="tsBuyLegend">
            <?php foreach ($st['buy_series'] as $s): ?>
                <span><i class="ts-sw" style="background: <?= esc($s['color'], 'attr') ?>"></i><?= esc($s['name']) ?><?= $badges($s) ?></span>
            <?php endforeach; ?>
        </div>
        <div class="ts-canvas"><canvas id="tsBuyChart" role="img" aria-label="Purchases received by supplier per period"></canvas></div>
    </div>

    <div class="ts-chart">
        <h6>Suppliers ranked by sales <span>&middot; <?= esc($w['label']) ?></span></h6>
        <div class="ts-scroll">
            <table class="ts-table" id="tsTable">
                <thead>
                    <tr>
                        <th>Supplier</th>
                        <th class="num">Units sold</th>
                        <th class="num">Sales (₱)</th>
                        <th class="num">Share</th>
                        <th class="num"><?= esc(preg_replace('/ \(same days\)$/', '', $st['vs_header'])) ?><?= str_ends_with($st['vs_header'], '(same days)') ? '<small>same days</small>' : '' ?></th>
                        <th class="num">Units received</th>
                        <th class="num">Purchases received (₱)</th>
                        <th class="num">Orders received</th>
                        <th>Last received</th>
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
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($st['table'] === []): ?>
                        <tr><td colspan="9" class="text-center py-4 ts-hint">No sales or purchases in this window.</td></tr>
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
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="ts-note"><?= esc(SupplierTrend::FOOTNOTE) ?> <a href="<?= esc(site_url('admin/procurement-report') . '?tab=suppliers', 'attr') ?>">Procurement Report &rsaquo; Suppliers</a>.</p>
    </div>
<?php else: ?>
    <div class="ts-chart">
        <h6><?= esc($single['name']) ?> &middot; sales vs purchases received<?= $badges($single) ?> <span>&middot; <?= esc($w['label']) ?></span></h6>
        <p class="ts-cap">Sales of items whose main supplier is <?= esc($single['name']) ?>, next to orders received from them.</p>
        <div class="ts-legend">
            <span><i class="ts-sw" style="background: <?= SupplierTrend::SALES_COLOR ?>"></i>Sales</span>
            <span><i class="ts-sw" style="background: <?= SupplierTrend::PURCHASES_COLOR ?>"></i>Purchases received</span>
        </div>
        <div class="ts-canvas"><canvas id="tsSingleChart" role="img" aria-label="Sales vs purchases received per period"></canvas></div>
        <?php if (in_array(true, $st['shaded'], true)): ?>
            <p class="ts-note">Light bars = no orders recorded yet in that period (<?= $st['orders_start'] !== null ? 'orders start ' . esc((new DateTimeImmutable($st['orders_start']))->format('M j, Y')) : 'no orders recorded yet' ?>).</p>
        <?php endif; ?>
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
        'shadeText'  => $st['no_orders'],
        'sales'      => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['sales_series']),
        'buy'        => array_map(static fn ($s) => ['name' => $s['name'], 'color' => $s['color'], 'values' => $s['values']], $st['buy_series']),
        'single'     => $single === null ? null : ['sales' => $single['sales'], 'purchases' => $single['purchases']],
        'colors'     => ['sales' => SupplierTrend::SALES_COLOR, 'buy' => SupplierTrend::PURCHASES_COLOR, 'placeholder' => SupplierTrend::PLACEHOLDER_COLOR],
    ]) ?>;
    if (typeof Chart === 'undefined') return;
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const full = v => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const short = v => v >= 1e6 ? '₱' + +(v / 1e6).toFixed(1) + 'M' : v >= 1000 ? '₱' + +(v / 1000).toFixed(1) + 'k' : '₱' + v;

    // Periods before the first recorded order: shaded, with the text in the middle.
    const shade = {
        id: 'tsShade',
        beforeDatasetsDraw(chart, args, opts) {
            if (!opts || opts.until < 0) return;
            const { ctx, chartArea: a, scales: { x } } = chart;
            const n = chart.data.labels.length;
            const right = opts.until >= n - 1 ? a.right : (x.getPixelForValue(opts.until) + x.getPixelForValue(opts.until + 1)) / 2;
            ctx.save();
            ctx.fillStyle = '#F2F0EA';
            ctx.fillRect(a.left, a.top, right - a.left, a.bottom - a.top);
            ctx.fillStyle = '#8A8D80';
            ctx.font = '12px Poppins, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(opts.text, (a.left + right) / 2, (a.top + a.bottom) / 2);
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
            y: { stacked, beginAtZero: true, grid: { color: '#EEECE5' }, ticks: { callback: short, maxTicksLimit: 6 } }
        }
    });
    const stackedSets = list => list.map(s => ({ label: s.name, data: s.values, backgroundColor: s.color, borderWidth: 0, maxBarThickness: 56 }));

    document.fonts.load('600 12px Poppins').catch(() => {}).finally(() => {
        Chart.defaults.font.family = "'Poppins', sans-serif";
        Chart.defaults.color = '#5C6152';
        const salesEl = document.getElementById('tsSalesChart');
        if (salesEl) {
            new Chart(salesEl, { type: 'bar', data: { labels: TS.labels, datasets: stackedSets(TS.sales) }, options: base(true), plugins: [soFar] });
        }
        const buyEl = document.getElementById('tsBuyChart');
        if (buyEl) {
            new Chart(buyEl, { type: 'bar', data: { labels: TS.labels, datasets: stackedSets(TS.buy) },
                options: base(true, { tsShade: { until: TS.shadeUntil, text: TS.shadeText } }), plugins: [shade, soFar] });
        }
        const oneEl = document.getElementById('tsSingleChart');
        if (oneEl && TS.single) {
            const top = Math.max(1, ...TS.single.sales, ...TS.single.purchases.map(v => v || 0));
            const stub = top * 0.012; // the thin light bar for a period with no orders recorded yet
            const buys = TS.single.purchases.map(v => v === null ? stub : v);
            const opts = base(false);
            opts.plugins.tooltip.callbacks.label = c => c.datasetIndex === 1 && TS.single.purchases[c.dataIndex] === null
                ? 'Purchases received: no orders recorded yet' : `${c.dataset.label}: ${full(c.raw)}`;
            new Chart(oneEl, {
                type: 'bar',
                data: { labels: TS.labels, datasets: [
                    { label: 'Sales', data: TS.single.sales, backgroundColor: TS.colors.sales, borderWidth: 0, maxBarThickness: 28 },
                    { label: 'Purchases received', data: buys, backgroundColor: TS.single.purchases.map(v => v === null ? TS.colors.placeholder : TS.colors.buy), borderWidth: 0, maxBarThickness: 28 }
                ] },
                options: opts,
                plugins: [soFar]
            });
        }
    });
})();
</script>
