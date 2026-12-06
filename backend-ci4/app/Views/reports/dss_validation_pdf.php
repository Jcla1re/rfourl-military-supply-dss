<?php
/**
 * Procurement Report > Validation as a PDF. Variables from ReorderAlertController::validationPdf(): $result (the
 * cached DssValidation result), $generatedAt. Every number comes from DssValidation::summary() (read-only).
 */

use App\Libraries\DssValidation as V;

$peso = static fn ($x): string => '₱' . number_format((float) $x, 0);
$pct  = static fn ($x): string => $x === null ? '—' : number_format((float) $x * 100, 1) . '%';
$num  = static fn ($x): string => abs((float) $x - round((float) $x)) < 0.05 ? number_format((float) $x, 0) : number_format((float) $x, 1);
$f    = static fn ($x, int $d = 3): string => $x === null ? '—' : number_format((float) $x, $d);
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #1c1c1c; }
    h1 { font-size: 15px; margin: 0 0 2px; }
    h2 { font-size: 12px; margin: 14px 0 4px; }
    h3 { font-size: 10px; margin: 10px 0 3px; }
    .sub { color: #555; margin-bottom: 8px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
    th, td { padding: 2px 4px; text-align: left; vertical-align: top; border-bottom: 1px solid #ccc; }
    th { background: #3d5230; color: #fff; border-bottom: 0; }
    .num { text-align: right; white-space: nowrap; }
    tr.sub td { background: #f7f6f2; font-weight: bold; }
    li { margin-bottom: 2px; }
    .warn { background: #fff4d6; padding: 4px 6px; margin: 6px 0; }
    .foot { margin-top: 10px; color: #777; }
</style>
</head>
<body>
    <h1>RfourL Military Supply &mdash; DSS validation</h1>
    <div class="sub">Run <?= esc(date('M j, Y, g:i A', strtotime((string) $result['generated_at']))) ?> &middot; official history ends <?= esc(date('M j, Y', strtotime((string) $result['history_end']))) ?> &middot; generated <?= esc($generatedAt) ?></div>
    <div class="warn"><?= esc(V::LIVE_NOTE) ?></div>

    <h2>Assumptions</h2>
    <ul><?php foreach ($result['assumptions'] as $a): ?><li><?= esc($a) ?></li><?php endforeach; ?></ul>

    <?php foreach (V::SCENARIOS as $key => $label): $sum = V::summary($result['scenarios'][$key]); ?>
        <h2>Scenario: <?= esc($label) ?> (neither scenario is primary)</h2>
        <?php foreach ($sum['groups'] as $group => $classes): if ($classes['All']['items'] === 0) { continue; } ?>
            <h3><?= $group === 'Combined' ? 'All holdout years combined' : 'Holdout ' . esc($group) ?> &middot; <?= (int) $classes['All']['items'] ?> items</h3>
            <table>
                <thead><tr><th>Class</th><th>Policy</th><th class="num">Items</th><th class="num">Stockout days</th><th class="num">Fill rate</th><th class="num">Cycle service level</th><th class="num">Orders</th><th class="num">Avg stock</th><th class="num">Total cost (no shortage)</th><th class="num">Lost pcs</th><th class="num">Lost pesos</th><th class="num">Total cost (with shortage)</th><th class="num">Monte Carlo CSL / target</th></tr></thead>
                <tbody>
                <?php foreach (['A', 'B', 'C', 'All'] as $c): if ($classes[$c]['items'] === 0) { continue; } ?>
                    <?php foreach (['system', 'owner2'] as $variant): $t = $classes[$c]['variants'][$variant]; ?>
                        <tr<?= $c === 'All' ? ' class="sub"' : '' ?>><td><?= $c === 'All' ? 'All' : 'Class ' . $c ?></td><td><?= esc(V::VARIANTS[$variant]) ?></td><td class="num"><?= (int) $t['items'] ?></td><td class="num"><?= $num($t['stockoutDays']) ?></td><td class="num"><?= $pct($t['fill']) ?></td><td class="num"><?= $pct($t['csl']) ?></td><td class="num"><?= $num($t['orders']) ?></td><td class="num"><?= number_format((float) $t['avgStock'], 1) ?></td><td class="num"><?= $peso($t['total']) ?></td><td class="num"><?= $num($t['lost']) ?></td><td class="num"><?= $peso($t['lostPesos']) ?></td><td class="num"><?= $peso($t['totalWithShortage']) ?></td>
                            <td class="num"><?= $variant === 'system' ? $pct($classes[$c]['mc']['csl']) . ($c === 'All' ? '' : ' / ' . (int) (V::TARGETS[$c] * 100) . '%') : '' ?></td></tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
            <table>
                <thead><tr><th>Wilcoxon (system vs owner low = <?= V::OWNER_LOW ?>)</th><th class="num">Items that differ</th><th class="num">System lower</th><th class="num">System higher</th><th class="num">p-value</th></tr></thead>
                <tbody>
                <?php foreach ($sum['tests'] as $t): if ($t['holdout'] !== (string) $group || $t['low'] !== V::OWNER_LOW) { continue; } ?>
                    <tr><td><?= esc($t['measure']) ?></td><td class="num"><?= (int) $t['n'] ?></td><td class="num"><?= (int) $t['aLower'] ?></td><td class="num"><?= (int) $t['aHigher'] ?></td><td class="num"><?= $t['p'] === null ? 'n/a' : number_format($t['p'], 4) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <?php if (! empty($result['kmeans']['scores'])): ?>
        <h2>K-Means cluster validity</h2>
        <table>
            <thead><tr><th>K</th><th class="num">Silhouette</th><th class="num">Davies&ndash;Bouldin</th><th class="num">Calinski&ndash;Harabasz</th><th class="num">ARI mean (<?= (int) $result['kmeans']['stability_seeds'] ?> seeds)</th><th class="num">ARI lowest</th></tr></thead>
            <tbody>
            <?php foreach ($result['kmeans']['scores'] as $s): ?>
                <tr<?= (int) $s['k'] === 3 ? ' class="sub"' : '' ?>><td><?= (int) $s['k'] ?><?= (int) $s['k'] === 3 ? ' (used)' : '' ?></td><td class="num"><?= $f($s['silhouette']) ?></td><td class="num"><?= $f($s['davies_bouldin']) ?></td><td class="num"><?= $s['calinski_harabasz'] === null ? '—' : number_format((float) $s['calinski_harabasz'], 0) ?></td><td class="num"><?= $f($s['ari_mean']) ?></td><td class="num"><?= $f($s['ari_min']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <div class="foot">Sensitivity checks (other owner thresholds, starting at ROP + Order Qty, delayed deliveries) and every item row are in the CSV export.</div>
</body>
</html>
