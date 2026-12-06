<?php
/**
 * K-Means cluster-validity card (Procurement Report > Validation, and the ABC tab of Sales & Demand Trends).
 * Read-only: scores from the last DSS validation run. Needs $kmeans (the cached 'kmeans' array or null) and $runAt.
 */
$kmeans = $kmeans ?? null;
$runAt  = $runAt ?? null;
$scores = $kmeans['scores'] ?? [];
$k3     = null;
foreach ($scores as $s) {
    if ((int) $s['k'] === 3) {
        $k3 = $s;
    }
}
$f = static fn ($x, int $d = 3): string => $x === null ? '—' : number_format((float) $x, $d);
?>
<style>
.dv-kcard { margin-top: 16px; }
.dv-scroll { overflow-x: auto; }
.dv-table { table-layout: auto; }
.dv-table td:nth-child(2) { min-width: 190px; }
.dv-table thead th { white-space: normal; line-height: 1.25; vertical-align: bottom; }
.dv-table tr.dv-used td { background: #E4EFDF; }
.dv-table tr.dv-sub td { background: #F7F6F2; font-weight: 700; }
.dv-badge { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: #3d5230; color: #fff; font-size: 11px; font-weight: 600; }
.dv-note { margin: 10px 0 0; color: #3d4333; font-size: 13px; line-height: 1.5; }
.dv-muted { color: #5C6152; font-size: 14px; margin: 6px 0; }
.dv-warn { margin: 10px 0; padding: 10px 14px; border-radius: 10px; background: #FFF4D6; color: #6b4e00; font-size: 14px; }
.dv-err { margin: 10px 0; padding: 10px 14px; border-radius: 10px; background: #FBE3E3; color: #8A1C1C; font-size: 14px; }
.dv-scenario { margin-top: 22px; }
.dv-scenario > h3 { font-size: 18px; font-weight: 800; margin: 0 0 4px; }
.dv-group { margin-top: 10px; background: #fff; border-radius: var(--radius-card); box-shadow: 0 1px 3px rgba(0,0,0,.06); padding: 10px 16px; }
.dv-group > summary { cursor: pointer; font-weight: 700; font-size: 15px; padding: 4px 0; }
.dv-group h4 { font-size: 13px; font-weight: 700; margin: 14px 0 6px; color: #3d4333; }
.dv-assume { margin: 8px 0 0; padding-left: 20px; font-size: 13px; color: #3d4333; line-height: 1.5; }
.dv-assume li { margin-bottom: 4px; }
.dv-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin: 14px 0 6px; }
.dv-meet { color: #2F5A27; font-weight: 600; }
.dv-miss { color: #8A1C1C; font-weight: 600; }
</style>
<div class="chart-card dv-kcard" id="kmeansValidity">
    <div class="card-head">
        <div>
            <h6>How well do the K-Means groups hold together?</h6>
            <p class="card-sub">Cluster-validity scores on the same data and scaling as the DSS, for K = 2 to 6<?= $runAt ? ' · from the validation run on ' . esc(date('M j, Y', strtotime((string) $runAt))) : '' ?>. Read-only: they do not change any class.</p>
        </div>
    </div>
    <?php if ($scores === [] || $k3 === null): ?>
        <p class="dv-muted" id="kmeansNone">No cluster scores yet. The owner can run the validation in Procurement Report › Validation.</p>
    <?php else: ?>
        <div class="dv-scroll">
        <table class="data-table inv-table dv-table" id="kmeansTable">
            <thead><tr>
                <th>K</th><th class="col-num">Silhouette (higher is better)</th><th class="col-num">Davies–Bouldin (lower is better)</th>
                <th class="col-num">Calinski–Harabasz (higher is better)</th><th class="col-num">Stability, average ARI over <?= (int) ($kmeans['stability_seeds'] ?? 10) ?> seeds</th><th class="col-num">Stability, lowest ARI</th><th>Group sizes</th>
            </tr></thead>
            <tbody>
            <?php foreach ($scores as $s): ?>
                <tr<?= (int) $s['k'] === 3 ? ' class="dv-used"' : '' ?>>
                    <td><?= (int) $s['k'] ?><?= (int) $s['k'] === 3 ? ' <span class="dv-badge">used by the DSS</span>' : '' ?></td>
                    <td class="col-num"><?= $f($s['silhouette']) ?></td>
                    <td class="col-num"><?= $f($s['davies_bouldin']) ?></td>
                    <td class="col-num"><?= $s['calinski_harabasz'] === null ? '—' : number_format((float) $s['calinski_harabasz'], 0) ?></td>
                    <td class="col-num"><?= $f($s['ari_mean']) ?></td>
                    <td class="col-num"><?= $f($s['ari_min']) ?></td>
                    <td><?= esc(implode(' / ', $s['sizes'] ?? [])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="dv-note" id="kmeansReason">
            <strong>Why K = 3:</strong> the DSS has three ABC classes with their own service targets, so it needs exactly three groups.
            K = 3 separates them strongly (silhouette <?= $f($k3['silhouette']) ?>; above 0.7 is usually read as strong) and is stable
            (adjusted Rand index <?= $f($k3['ari_mean'], 2) ?> on average, lowest <?= $f($k3['ari_min'], 2) ?>, when K-Means is started from other random seeds).
            K = 3 does not score best on every measure: other K values score higher on some, and Calinski–Harabasz rises with K.
            The choice of three comes from the three ABC classes, not from these scores.
        </p>
        <p class="dv-note">
            <?= (int) ($kmeans['n_items'] ?? 0) ?> active items, <?= (int) ($kmeans['zero_demand_items'] ?? 0) ?> of them with no demand in the window, so only <?= (int) ($kmeans['distinct_points'] ?? 0) ?> distinct points.
            Features: log(1 + average daily demand) and log(1 + standard deviation), scaled 0–1; K-Means with 10 starts and a fixed seed, as the DSS runs it.
            ARI = how similar the groups stay when the starting seed changes (1 = identical).
        </p>
    <?php endif; ?>
</div>
