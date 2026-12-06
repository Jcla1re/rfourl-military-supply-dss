<?php
/**
 * Procurement Report > Validation (owner only): how well the DSS did on years that are already known. Read-only; it
 * shows the cached result of `php spark dss:validate` (App\Libraries\DssValidation). Needs $validation (status()).
 */

use App\Libraries\DssValidation as V;
use App\Libraries\RealSales;

$st      = $validation ?? ['result' => null, 'stale' => false, 'running' => false, 'last' => null];
$r       = $st['result'];
$last    = $st['last'];
$peso    = static fn ($x): string => '₱' . number_format((float) $x, 0);
$pct     = static fn ($x): string => $x === null ? '—' : number_format((float) $x * 100, 1) . '%';
$num     = static fn ($x): string => abs((float) $x - round((float) $x)) < 0.05 ? number_format((float) $x, 0) : number_format((float) $x, 1);
$histEnd = $r['history_end'] ?? RealSales::settings()['end'];
$runDate = $r ? date('M j, Y, g:i A', strtotime((string) $r['generated_at'])) : null;

/** One results row (a class, or All, for one policy variant). */
$row = static function (string $class, string $variant, array $t) use ($peso, $pct, $num): string {
    $target = $class === 'All' ? '' : (int) (V::TARGETS[$class] * 100) . '%';
    $cls    = $class === 'All' ? ' class="dv-sub"' : '';

    return '<tr' . $cls . '><td>' . esc($class === 'All' ? 'All' : 'Class ' . $class) . '</td><td>' . esc(V::VARIANTS[$variant]) . '</td>'
        . '<td class="col-num">' . (int) $t['items'] . '</td>'
        . '<td class="col-num">' . $num($t['stockoutDays']) . '</td>'
        . '<td class="col-num">' . $pct($t['fill']) . '</td>'
        . '<td class="col-num">' . $pct($t['csl']) . '</td>'
        . '<td class="col-num">' . $target . '</td>'
        . '<td class="col-num">' . $num($t['orders']) . '</td>'
        . '<td class="col-num">' . number_format((float) $t['avgStock'], 1) . '</td>'
        . '<td class="col-num">' . $peso($t['ordering']) . '</td>'
        . '<td class="col-num">' . $peso($t['holding']) . '</td>'
        . '<td class="col-num">' . $peso($t['total']) . '</td>'
        . '<td class="col-num">' . $num($t['lost']) . '</td>'
        . '<td class="col-num">' . $peso($t['lostPesos']) . '</td>'
        . '<td class="col-num">' . $peso($t['totalWithShortage']) . '</td></tr>';
};
$head = '<thead><tr><th>Class</th><th>Policy</th><th class="col-num">Items</th><th class="col-num">Stockout days</th><th class="col-num">Fill rate</th><th class="col-num">Cycle service level</th><th class="col-num">Class target</th><th class="col-num">Orders</th><th class="col-num">Average stock (pcs, items added)</th><th class="col-num">Ordering cost</th><th class="col-num">Holding cost</th><th class="col-num">Total cost (no shortage cost)</th><th class="col-num">Lost pieces</th><th class="col-num">Lost pesos (shortage cost)</th><th class="col-num">Total cost (with shortage cost)</th></tr></thead>';
?>
<section id="dssValidation" class="dv-wrap">
    <div class="dv-top">
        <div>
            <p class="dv-muted" id="dvIntro" style="margin:0">
                How the DSS would have done on years that are already known: its Reorder Point and Order Qty (the system) against the owner's usual way of ordering,
                replayed day by day on real sales, plus a Monte Carlo check and the K-Means cluster scores. This only measures the DSS; it never changes it.
            </p>
            <?php if ($r): ?><p class="dv-muted" id="dvRunDate" style="margin:4px 0 0">Validation run on <?= esc($runDate) ?>. Official history ends <?= esc(date('M j, Y', strtotime((string) $r['history_end']))) ?>.</p><?php endif; ?>
        </div>
        <form method="post" action="<?= site_url('admin/procurement-report/validation/run') ?>" id="dvRunForm">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-outline-secondary pr-export-btn" id="dvRun"<?= $st['running'] ? ' disabled' : '' ?>><i class="bi bi-play-circle" aria-hidden="true"></i> <?= $st['running'] ? 'Validation running…' : 'Run validation' ?></button>
        </form>
    </div>

    <p class="dv-warn" id="dvLive"><?= esc(V::LIVE_NOTE) ?></p>
    <?php if ($st['running']): ?><p class="dv-warn" id="dvRunning">A validation is running. It takes a few minutes; reload this tab to see it.</p><?php endif; ?>
    <?php if ($last && ! $last['ok'] && $last['error'] !== ''): ?><p class="dv-err" id="dvError" role="alert">The last validation run failed (<?= esc(date('M j, Y, g:i A', strtotime((string) $last['finished_at']))) ?>): <?= esc($last['error']) ?><?= $r ? ' The result below is from the earlier run.' : '' ?></p><?php endif; ?>
    <?php if ($r && $st['stale']): ?><p class="dv-warn" id="dvStale">Sales, prices, lead times or DSS settings have changed since this validation was run (<?= esc($runDate) ?>). Run it again to refresh these numbers.</p><?php endif; ?>

    <?php if (! $r): ?>
        <p class="dv-muted" id="dvEmpty"><?= $histEnd === null ? esc(V::NO_HISTORY_END) : 'No validation has been run yet. Click “Run validation” to start it.' ?></p>
    <?php else: ?>
        <details class="dv-group" id="dvAssumptions" open>
            <summary>Assumptions</summary>
            <ul class="dv-assume">
                <?php foreach ($r['assumptions'] as $a): ?><li><?= esc($a) ?></li><?php endforeach; ?>
            </ul>
        </details>

        <?php foreach (V::SCENARIOS as $key => $label): $sum = V::summary($r['scenarios'][$key]); ?>
            <div class="dv-scenario" id="dvScenario-<?= esc($key) ?>">
                <h3>Scenario: <?= esc($label) ?></h3>
                <p class="dv-muted">
                    <?= $key === 'all' ? 'Every real sale line counts.' : 'Bulk-flagged sale lines are left out of everything.' ?>
                    Neither scenario is marked as the main one.
                </p>
                <?php foreach ($sum['groups'] as $group => $classes): $yr = $group === 'Combined' ? null : $r['scenarios'][$key][$group]; ?>
                    <details class="dv-group" id="dv-<?= esc($key) ?>-<?= esc($group) ?>"<?= $group === 'Combined' ? ' open' : '' ?>>
                        <summary><?= $group === 'Combined' ? 'All holdout years combined (' . esc(implode(', ', $r['years'])) . ')' : 'Holdout ' . esc($group) ?> · <?= (int) $classes['All']['items'] ?> items</summary>
                        <?php if ($yr): ?>
                            <p class="dv-note">DSS inputs as of <?= esc(date('M j, Y', strtotime($yr['asOf']))) ?> · classes of all <?= (int) $yr['active'] ?> active items: A <?= (int) $yr['classCounts']['A'] ?>, B <?= (int) $yr['classCounts']['B'] ?>, C <?= (int) $yr['classCounts']['C'] ?> · items with at least <?= V::MIN_YEARLY_UNITS ?> units a year: <?= (int) $yr['qualifying'] ?>.</p>
                        <?php endif; ?>
                        <?php if ($classes['All']['items'] === 0): ?>
                            <p class="dv-muted">No item reached <?= V::MIN_YEARLY_UNITS ?> units a year in the window before this year.</p>
                        <?php else: ?>
                            <h4>System against the owner's rule (low = <?= V::OWNER_LOW ?>)</h4>
                            <div class="dv-scroll"><table class="data-table inv-table dv-table"><?= $head ?><tbody>
                                <?php foreach (['A', 'B', 'C', 'All'] as $c): if ($classes[$c]['items'] === 0) { continue; } ?>
                                    <?= $row($c, 'system', $classes[$c]['variants']['system']) ?>
                                    <?= $row($c, 'owner2', $classes[$c]['variants']['owner2']) ?>
                                <?php endforeach; ?>
                            </tbody></table></div>

                            <h4>Wilcoxon signed-rank test, system against the owner's rule (low = <?= V::OWNER_LOW ?>), paired per item</h4>
                            <div class="dv-scroll"><table class="data-table inv-table dv-table"><thead><tr><th>Measure</th><th class="col-num">Items that differ</th><th class="col-num">System lower</th><th class="col-num">System higher</th><th class="col-num">Equal (dropped)</th><th class="col-num">p-value (two-sided, exact)</th></tr></thead><tbody>
                                <?php foreach ($sum['tests'] as $t): if ($t['holdout'] !== (string) $group || $t['low'] !== V::OWNER_LOW) { continue; } ?>
                                    <tr><td><?= esc($t['measure']) ?></td><td class="col-num"><?= (int) $t['n'] ?></td><td class="col-num"><?= (int) $t['aLower'] ?></td><td class="col-num"><?= (int) $t['aHigher'] ?></td><td class="col-num"><?= (int) $t['tied'] ?></td><td class="col-num"><?= $t['p'] === null ? 'n/a (no differences)' : number_format($t['p'], 4) ?></td></tr>
                                <?php endforeach; ?>
                            </tbody></table></div>
                            <p class="dv-note">"System lower" = the system's number is lower for that many items. A small p-value (under 0.05) means the difference is unlikely to be chance, whichever policy is lower. Low = 0 and 5 are in the export.</p>

                            <h4>Sensitivity checks (all classes together)</h4>
                            <div class="dv-scroll"><table class="data-table inv-table dv-table"><?= $head ?><tbody>
                                <?php foreach (V::VARIANTS as $variant => $vl): if (in_array($variant, ['system', 'owner2'], true)) { continue; } ?>
                                    <?= $row('All', $variant, $classes['All']['variants'][$variant]) ?>
                                <?php endforeach; ?>
                            </tbody></table></div>

                            <h4>Monte Carlo: <?= number_format(V::RUNS) ?> simulated years per item, system policy</h4>
                            <div class="dv-scroll"><table class="data-table inv-table dv-table"><thead><tr><th>Class</th><th class="col-num">Items</th><th class="col-num">Achieved cycle service level</th><th class="col-num">Class target</th><th class="col-num">Achieved fill rate</th></tr></thead><tbody>
                                <?php foreach (['A', 'B', 'C', 'All'] as $c): if ($classes[$c]['items'] === 0) { continue; } $mc = $classes[$c]['mc']; ?>
                                    <tr<?= $c === 'All' ? ' class="dv-sub"' : '' ?>><td><?= $c === 'All' ? 'All' : 'Class ' . $c ?></td><td class="col-num"><?= (int) $classes[$c]['items'] ?></td>
                                        <td class="col-num <?= $c !== 'All' ? ($mc['csl'] >= V::TARGETS[$c] ? 'dv-meet' : 'dv-miss') : '' ?>"><?= $pct($mc['csl']) ?></td>
                                        <td class="col-num"><?= $c === 'All' ? '' : (int) (V::TARGETS[$c] * 100) . '%' ?></td><td class="col-num"><?= $pct($mc['fill']) ?></td></tr>
                                <?php endforeach; ?>
                            </tbody></table></div>
                        <?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

    <?php endif; ?>
    <?= view('admin/_kmeans_validity', ['kmeans' => $r['kmeans'] ?? null, 'runAt' => $r['generated_at'] ?? null]) ?>
</section>
