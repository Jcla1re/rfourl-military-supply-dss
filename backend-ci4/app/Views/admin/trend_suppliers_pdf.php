<?php
/**
 * Trend Analysis > Suppliers as a PDF (Dompdf; same look as admin/trend_analysis_pdf). Charts are server-drawn SVG
 * (App\Libraries\SupplierTrendPdfCharts).
 *
 * @var array                 $d           App\Libraries\SupplierTrend::build()
 * @var array<string, string> $charts      data URIs: sales + buy, or single
 * @var string                $generatedAt
 */

use App\Libraries\SupplierTrend;

$w      = $d['window'];
$cmp    = $d['compare'];
$total  = $d['total'];
$single = $d['single'];
$g      = $d['group'];
$peso   = static fn (int $cents): string => esc(SupplierTrend::peso($cents));
$plain  = static fn (int $cents): string => number_format($cents / 100, 2);
$badge  = static fn (array $s): string => ($s['sample'] ? ' (Sample)' : '') . ($s['archived'] ? ' (archived)' : '');
$change = static fn (array $c): string => match ($c['kind']) {
    'up'    => '▲ ' . $c['pct'] . '%',
    'down'  => '▼ ' . abs($c['pct']) . '%',
    'flat'  => '0%',
    'new'   => 'New',
    default => '—',
};
// Real sales only, over the days with real data in both periods ("vs Jan 1 – Jul 29, 2025 (real data only)").
$cmpText = $cmp['text'] . ($d['sample']['on'] && ! $cmp['real_only'] ? ' (real only)' : '');
$rows    = $single === null ? $d['table'] : array_values(array_filter($d['table'], static fn ($r) => $r['key'] === $single['key']));
$sp      = $d['sample'];   // the SAMPLE purchase history: shown apart from the real purchases, never added to them
$spOn    = $sp['on'];
$stock   = $sp['stock_text']; // whole sample period, never the window (null when no sample is shown)
$singleSp = $single !== null && $spOn && $single['orders_sp'] > 0;
$singleSs = $single !== null && $spOn && $single['units_ss'] > 0;
// Real purchases against the Purchases Journal, over the official dates only (the Journal still lists the test orders).
$reconcile = $d['journal_text'];
$lightText = $spOn || $d['shade_text'] !== $d['no_orders']
    ? lcfirst($d['shade_text'])
    : 'no orders recorded yet in that period (' . ($d['orders_start'] !== null ? 'orders start ' . (new DateTimeImmutable($d['orders_start']))->format('M j, Y') : 'no orders recorded yet') . ')';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Sales &amp; Demand Trends — Suppliers | RfourL</title>
<style>
    @page { margin: 34px 36px 44px 36px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1F2617; line-height: 1.45; }
    h1 { font-size: 20px; margin: 0 0 2px; color: #2C3A1E; }
    h2 { font-size: 13px; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 2px solid #71AA60; color: #2C3A1E; page-break-after: avoid; }
    p { margin: 4px 0; }
    .store { font-size: 11px; color: #5C6152; margin-bottom: 8px; }
    .note { font-size: 8.5px; color: #5C6152; margin: 4px 0; }
    img { display: block; }
    table { width: 100%; border-collapse: collapse; }
    table.meta td { padding: 2px 8px 2px 0; border: 0; vertical-align: top; }
    table.meta td.k { width: 120px; color: #5C6152; }
    table.data { margin: 6px 0; }
    table.data th { background: #2C3A1E; color: #fff; font-size: 7.5px; padding: 4px 3px; text-align: left; border: 1px solid #2C3A1E; }
    table.data td { padding: 3px 3px; border: 1px solid #D9D6CC; font-size: 8.5px; }
    table.data tr.total td { background: #E4EFDF; font-weight: bold; }
    table.data tr { page-break-inside: avoid; }
    thead { display: table-header-group; }
    .num { text-align: right; }
    .nowrap { white-space: nowrap; }
    .sw { display: inline-block; width: 7px; height: 7px; }
    table.cards { border-collapse: separate; border-spacing: 6px 0; width: 100%; page-break-inside: avoid; }
    table.cards td { border: 1px solid #D9D6CC; border-radius: 6px; padding: 8px 9px; vertical-align: top; background: #fff; }
    .card-label { font-size: 8.5px; color: #5C6152; }
    .card-value { font-size: 16px; font-weight: bold; color: #1F2617; margin: 3px 0 2px; }
    .card-value.text { font-size: 12px; padding: 3px 0 2px; }
    .card-sub { font-size: 8px; color: #5C6152; }
    .chart { margin: 6px 0; page-break-inside: avoid; }
    .sp-note { font-size: 8.5px; color: #5C3D0B; background: #FDF6E3; border: 1px solid #EED89A; padding: 4px 6px; margin: 4px 0; }
    .badge { font-size: 7.5px; font-weight: bold; color: #7A5A0B; background: #FBEFC9; border: 1px solid #EED89A; padding: 0 3px; }
    table.data td.sp { background: #FDFBF4; }
    table.data th.group { text-align: center; background: #71AA60; border-color: #71AA60; }
    table.data th.group.sp { background: #B08A2E; border-color: #B08A2E; }
</style>
</head>
<body>

<h1>Sales &amp; Demand Trends — Suppliers</h1>
<div class="store">RfourL Military Supply</div>
<table class="meta">
    <tr><td class="k">Grouping</td><td><?= esc(SupplierTrend::GROUP_LABELS[$g]) ?> (<?= esc(SupplierTrend::WINDOW_TEXT[$g]) ?>)</td></tr>
    <tr><td class="k">Window</td><td><?= esc($w['label']) ?></td></tr>
    <tr><td class="k">Compared with</td><td><?= $cmp['cur_label'] !== '' ? esc($cmp['cur_label']) . ' ' : '' ?><?= esc($cmpText) ?></td></tr>
    <tr><td class="k">Supplier</td><td><?= $single === null ? 'All suppliers' : esc($single['name'] . $badge($single)) ?></td></tr>
</table>

<?php if ($single === null): ?>
    <h2>Summary</h2>
    <table class="cards"><tr>
        <td>
            <div class="card-label"><?= $g === 'y' ? 'Sales, all years' : 'Sales in this window' ?></div>
            <div class="card-value"><?= $peso($total['cents']) ?><?= $spOn ? ' <span class="card-sub">real</span>' : '' ?></div>
            <?php if ($spOn && $total['units_ss'] > 0): ?><div class="card-sub">· <?= $peso($total['cents_ss']) ?> sample <span class="badge">Sample</span></div><?php endif; ?>
            <div class="card-sub"><?= $cmp['cur_label'] !== '' ? esc($cmp['cur_label']) . ': ' : '' ?><?= esc($change($total['change'])) ?> <?= esc($cmpText) ?></div>
        </td>
        <td>
            <div class="card-label">Purchases received</div>
            <?php if ($spOn): ?>
                <div class="card-value"><?= $peso($total['cents_in']) ?> <span class="card-sub">real</span></div>
                <?php if ($total['orders_sp'] > 0): ?><div class="card-sub">· <?= $peso($total['cents_sp']) ?> sample <span class="badge">Sample</span></div><?php endif; ?>
                <div class="card-sub">Real and sample are never added together.</div>
            <?php else: ?>
                <div class="card-value"><?= $peso($total['cents_in']) ?></div>
                <div class="card-sub"><?= esc($d['no_orders']) ?></div>
            <?php endif; ?>
        </td>
        <td>
            <div class="card-label">Top supplier</div>
            <?php if ($d['top'] !== null): ?>
                <div class="card-value text"><?= esc($d['top']['name'] . ($d['top']['from_sample'] ? ' (Sample)' : '') . $badge($d['top'])) ?></div>
                <div class="card-sub"><?= (int) round((float) $d['top']['share']) ?>% of <?= $d['top']['from_sample'] ? 'sample sales (no real sales in this window)' : 'sales' ?></div>
            <?php else: ?>
                <div class="card-value text">—</div>
                <div class="card-sub">No sales in this window</div>
            <?php endif; ?>
        </td>
        <?php if ($d['none_cents'] > 0): ?>
            <td>
                <div class="card-label">No main supplier</div>
                <div class="card-value"><?= $peso($d['none_cents']) ?></div>
                <div class="card-sub">Sales of items with no main supplier set</div>
            </td>
        <?php endif; ?>
    </tr></table>

    <h2>Sales by supplier</h2>
    <p class="note"><?= esc($sp['sales_caption']) ?></p>
    <div class="chart"><img src="<?= $charts['sales'] ?>" width="680" height="230" alt="Sales by supplier"></div>
    <?php if ($d['sales_shade_runs'] !== []): ?><p class="note">Shaded: <?= esc($d['sales_shade_text']) ?>.</p><?php endif; ?>

    <h2>Purchases received by supplier</h2>
    <p class="note"><?= esc($sp['caption']) ?></p>
    <?php if ($sp['stale']): ?><p class="sp-note"><?= esc($sp['stale_text']) ?></p><?php endif; ?>
    <div class="chart"><img src="<?= $charts['buy'] ?>" width="680" height="230" alt="Purchases received by supplier"></div>
    <?php if ($d['shade_runs'] !== []): ?><p class="note">Shaded: <?= esc(ucfirst($lightText)) ?>.</p><?php endif; ?>
    <?php if ($spOn): ?><p class="sp-note"><?= esc($sp['legend']) ?><?= $d['buy_sp_series'] !== [] ? ' (hatched bars)' : '' ?>. <?= esc($sp['note']) ?></p><?php endif; ?>
    <?php if ($stock !== null): ?><p class="note"><?= esc($stock) ?></p><?php endif; ?>
    <p class="note"><?= esc($reconcile) ?></p>
<?php else: ?>
    <h2><?= esc($single['name']) ?> · sales vs purchases received</h2>
    <p class="note">Sales of items whose main supplier is <?= esc($single['name']) ?>, next to orders received from them.<?= $spOn ? ' ' . esc($sp['caption']) : '' ?></p>
    <?php if ($sp['stale']): ?><p class="sp-note"><?= esc($sp['stale_text']) ?></p><?php endif; ?>
    <div class="chart"><img src="<?= $charts['single'] ?>" width="680" height="230" alt="Sales vs purchases received"></div>
    <?php if ($spOn): ?>
        <?php if ($singleSs): ?><p class="note">Sales in this window: <?= $peso($single['cents']) ?> real · <?= $peso($single['cents_ss']) ?> sample <span class="badge">Sample</span></p><?php endif; ?>
        <p class="note">Purchases received in this window: <?= $peso($single['cents_in']) ?> real<?php if ($singleSp): ?> · <?= $peso($single['cents_sp']) ?> sample <span class="badge">Sample</span><?php endif; ?></p>
        <p class="sp-note"><?= esc($sp['legend']) ?><?= $singleSp ? ' (hatched bars)' : '' ?>. <?= esc($sp['note']) ?></p>
        <?php if ($stock !== null): ?><p class="note"><?= esc($stock) ?></p><?php endif; ?>
    <?php endif; ?>
    <?php if (in_array(true, $d['shaded'], true)): ?>
        <p class="note">Light bars = <?= esc($lightText) ?>.</p>
    <?php endif; ?>
    <p class="note"><?= esc($reconcile) ?></p>
<?php endif; ?>

<h2>Suppliers ranked by sales</h2>
<table class="data">
    <thead><?php // the whole thead (group row included) repeats on every page (display: table-header-group) ?>
        <?php if ($spOn): ?>
            <tr><th></th><th colspan="8" class="group"><?= esc($d['real_group']) ?></th><th colspan="5" class="group sp">Sample (prepared by the researchers)</th></tr>
        <?php endif; ?>
        <tr>
            <th style="width: 16%">Supplier</th><th class="num">Units sold</th><th class="num">Sales (₱)</th><th class="num">Share</th>
            <th class="num"><?= esc($d['vs_header']) ?></th><th class="num">Units received</th><th class="num">Purchases received (₱)</th>
            <th class="num">Orders received</th><th>Last received</th>
            <?php if ($spOn): ?><th class="num">Units sold</th><th class="num">Sales (₱)</th><th class="num">Units received</th><th class="num">Purchases received (₱)</th><th class="num">Receipts</th><?php endif; ?>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><span class="sw" style="background: <?= esc($r['color'], 'attr') ?>"></span> <?= esc($r['name'] . $badge($r)) ?></td>
                <td class="num"><?= $r['units'] > 0 ? number_format($r['units']) : '—' ?></td>
                <td class="num"><?= $r['cents'] !== 0 ? $plain($r['cents']) : '—' ?></td>
                <td class="num"><?= $r['share'] !== null && $r['cents'] !== 0 ? (int) round($r['share']) . '%' : '—' ?></td>
                <td class="num"><?= esc(SupplierTrend::changeText($r['change'])) ?></td>
                <td class="num"><?= $r['orders'] > 0 ? number_format($r['units_in']) : '—' ?></td>
                <td class="num"><?= $r['orders'] > 0 ? $plain($r['cents_in']) : '—' ?></td>
                <td class="num"><?= $r['orders'] > 0 ? $r['orders'] : '—' ?></td>
                <td class="nowrap"><?= $r['last'] !== null ? esc((new DateTimeImmutable($r['last']))->format('M j, Y')) : '—' ?></td>
                <?php if ($spOn): ?>
                    <td class="num sp"><?= $r['units_ss'] > 0 ? number_format($r['units_ss']) : '—' ?></td>
                    <td class="num sp"><?= $r['units_ss'] > 0 ? $plain($r['cents_ss']) : '—' ?></td>
                    <td class="num sp"><?= $r['orders_sp'] > 0 ? number_format($r['units_sp']) : '—' ?></td>
                    <td class="num sp"><?= $r['orders_sp'] > 0 ? $plain($r['cents_sp']) : '—' ?></td>
                    <td class="num sp"><?= $r['orders_sp'] > 0 ? $r['orders_sp'] : '—' ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if ($rows === []): ?>
            <tr><td colspan="<?= $spOn ? 14 : 9 ?>">No sales or purchases in this window.</td></tr>
        <?php endif; ?>
        <?php if ($single === null): ?>
            <tr class="total">
                <td>Total</td><td class="num"><?= number_format($total['units']) ?></td><td class="num"><?= $plain($total['cents']) ?></td>
                <td class="num"><?= $total['cents'] > 0 ? '100%' : '—' ?></td><td class="num"><?= esc(SupplierTrend::changeText($total['change'])) ?></td>
                <td class="num"><?= number_format($total['units_in']) ?></td><td class="num"><?= $plain($total['cents_in']) ?></td>
                <td class="num"><?= $total['orders'] ?></td><td></td>
                <?php if ($spOn): ?>
                    <td class="num sp"><?= number_format($total['units_ss']) ?></td><td class="num sp"><?= $plain($total['cents_ss']) ?></td>
                    <td class="num sp"><?= number_format($total['units_sp']) ?></td><td class="num sp"><?= $plain($total['cents_sp']) ?></td><td class="num sp"><?= $total['orders_sp'] ?></td>
                <?php endif; ?>
            </tr>
        <?php endif; ?>
    </tbody>
</table>
<p class="note" id="vsNote"><?= esc($d['vs_note']) ?>.</p>
<p class="note"><?= esc(SupplierTrend::FOOTNOTE) ?> Procurement Report › Suppliers (<?= esc(site_url('admin/procurement-report') . '?tab=suppliers') ?>).</p>
<p class="note">Generated <?= esc($generatedAt) ?></p>

</body>
</html>
