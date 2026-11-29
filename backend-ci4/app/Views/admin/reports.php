<?php
/**
 * Owner > Reports. Variables from ReportsController::index():
 * @var string $type    sales | purchases | summary | inventory
 * @var string $from    Y-m-d
 * @var string $to      Y-m-d
 * @var string $group   day | week | month
 * @var array  $report  the report's data (App\Libraries\AccountingReports)
 *
 * Money in tables: the peso sign once, in the column header ("Gross (₱)"); the cells are plain
 * numbers. Outside tables (the summary boxes, cards, notes) amounts keep "₱8,090.00".
 */
use App\Libraries\AccountingReports;

$peso    = static fn (float $n): string => '₱' . number_format($n, 2);
$num     = static fn (float $n): string => number_format($n, 2);
$dated   = in_array($type, AccountingReports::DATED_TYPES, true);
$query   = static fn (array $q): string => http_build_query($q);
$base    = ['type' => $type, 'from' => $from, 'to' => $to, 'group' => $group];
$current = $dated ? $query($base) : $query(['type' => $type]);
$tabLink = static fn (string $t): string => site_url('admin/reports') . '?' . ($t === 'inventory' ? $query(['type' => $t]) : $query(['type' => $t] + $base));
$periodText = AccountingReports::periodText($from, $to);
$plural  = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);

/** The date-range button's short dates: "Nov 23", "Nov 1 – 30", "Nov 30 – Dec 6"; the year only when not this year. */
$shortDates = static function (string $from, string $to): string {
    [$f, $t] = [strtotime($from), strtotime($to)];
    $year    = date('Y', $f) !== date('Y') ? ', ' . date('Y', $f) : '';
    if (date('Y', $f) !== date('Y', $t)) {
        return date('M j, Y', $f) . ' – ' . date('M j, Y', $t);
    }
    if ($from === $to) {
        return date('M j', $f) . $year;
    }

    return date('M j', $f) . ' – ' . date(date('n', $f) === date('n', $t) ? 'j' : 'M j', $t) . $year;
};

/** The line under a journal's title, for its grouping. */
$journalCaption = static fn (string $what): string => $what . ', with a subtotal per ' . $group . '.';

/** The "Group by Day | Week | Month" control at the top right of a card; the choice stays in ?group=. */
$groupBy = static function () use ($base, $group, $query): string {
    $html = '<div class="rp-group" role="group" aria-label="Group by"><span class="rp-group-label">Group by</span><div class="rp-seg">';
    foreach (AccountingReports::GROUPS as $key => $label) {
        $on    = $key === $group;
        $html .= '<a class="rp-seg-btn' . ($on ? ' active' : '') . '" href="' . site_url('admin/reports') . '?' . esc($query(['group' => $key] + $base), 'attr') . '"'
            . ($on ? ' aria-current="true"' : '') . ' data-group="' . $key . '">' . esc($label) . '</a>';
    }

    return $html . '</div></div>';
};
?>
<?= $this->extend('layouts/admin_layout') ?>

<?= $this->section('content') ?>
<style>
.rp-tabs { display: flex; gap: 4px; margin-bottom: 16px; border-bottom: 1px solid #dcdad2; flex-wrap: wrap; }
.rp-tab { padding: 10px 16px; font-size: 14px; font-weight: 500; color: #5C6152; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; border-radius: 8px 8px 0 0; }
.rp-tab:hover { color: #1F2617; background: #F2F0EA; }
.rp-tab:focus-visible { outline: 2px solid #4b6a3f; outline-offset: 2px; }
.rp-tab.active { color: #1F2617; font-weight: 600; border-bottom-color: #4b6a3f; }
.rp-filter { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; margin-bottom: 16px; }
.rp-filter label { display: block; font-size: 12px; font-weight: 500; color: #5C6152; margin-bottom: 4px; }
.rp-filter input[type=date] { height: 40px; padding: 0 10px; font-size: 14px; border: 1px solid #ccc; border-radius: var(--radius-control); }
/* From, To and Show: hidden for a preset, beside the date-range button for a custom range. */
.rp-custom { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; }
.rp-custom[hidden] { display: none; }
.rp-filter .btn.btn-success { padding: 0 18px; font-size: 14px; font-weight: 600; }
.rp-range-dates { color: #5C6152; font-weight: 400; }
/* Every button in the filter row is 40px tall and never shrinks; the Export pair sits at the
   right end and wraps to its own line when the row runs out of room. */
.rp-filter .btn { display: inline-flex; align-items: center; gap: 7px; height: 40px; white-space: nowrap; flex-shrink: 0; }
.rp-exports { display: flex; gap: 10px; flex-wrap: wrap; margin-left: auto; }
/* Secondary button (date range, Export PDF/CSV): same resting look as the Procurement Report's
   Export buttons. Reports-only; .btn-outline-secondary still supplies the shared hover and focus. */
.btn.rp-btn-secondary { padding: 0 16px; border: 1px solid #D6D2C6; border-radius: 10px; background: #fff; color: #1F2617; font-size: 14px; font-weight: 500; }
/* The date-range menu */
.rp-range .dropdown-menu { min-width: 180px; padding: 6px; border: 1px solid #E3E0D7; border-radius: 10px; box-shadow: 0 8px 24px rgba(31, 38, 23, .12); }
.rp-range .dropdown-item { border-radius: 6px; padding: 7px 10px; font-size: 13px; color: #1F2617; }
.rp-range .dropdown-item:hover, .rp-range .dropdown-item:focus { background: #F2F0EA; color: #1F2617; }
.rp-range .dropdown-item.active { background: #E4EFDF; color: #2F5A27; font-weight: 500; }
.rp-range .dropdown-divider { margin: 6px 4px; border-color: #E3E0D7; opacity: 1; }
/* Inventory Value: "As of now" instead of the dates */
.rp-asof { display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 14px; border-radius: 999px; background: #F2F0EA; color: #3A4030; font-size: 14px; font-weight: 500; }
.rp-asof i { color: #4b6a3f; }
/* A card's title row: the title on the left, Group by on the right */
.page-wrap .page-panel { padding: 18px 20px 20px; border-radius: 12px; }
.rp-card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; margin-bottom: 12px; }
.rp-card-head .rp-period { margin: 0; }
.rp-card-head .rp-caption { margin: 2px 0 0; }
.rp-group { display: inline-flex; align-items: center; gap: 8px; }
.rp-group-label { font-size: 12px; font-weight: 400; color: #5C6152; }
.rp-seg { display: inline-flex; padding: 2px; border: 1px solid #D6D2C6; border-radius: 8px; background: #fff; }
.rp-seg-btn { padding: 4px 12px; border-radius: 6px; font-size: 13px; font-weight: 500; color: #3A4030; background: transparent; text-decoration: none; line-height: 20px; }
.rp-seg-btn:not(.active):hover { color: #3A4030; background: #F7F5F0; }
.rp-seg-btn:focus-visible { outline: 2px solid #4b6a3f; outline-offset: 1px; }
.rp-seg-btn.active { background: #EAF1E3; color: #2F5A27; font-weight: 600; }
.rp-caption { color: #5C6152; font-size: 12px; margin: -4px 0 12px; }
.rp-period { color: #5C6152; font-size: 13px; margin: 0 0 12px; }
.rp-period strong { color: #1F2617; font-weight: 600; }
/* Report tables: 13px rows on one line, a beige header band (also behind the sticky header). */
.data-table.rp-table { font-size: 13px; }
.data-table.rp-table th { --th-bg: #F4F2EC; padding: 10px; font-size: 11px; font-weight: 600; letter-spacing: .04em; border-bottom: 1px solid #E3E0D7; white-space: nowrap; }
.data-table.rp-table td { padding: 9px 10px; border-bottom-color: #EEEBE4; }
.rp-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.rp-table th.num { text-align: right; }
.data-table.rp-table tr.rp-sub td { background: #F4F2EC; font-weight: 500; color: #3A4030; }
.data-table.rp-table tr.rp-total td { background: #E4EFDF; font-weight: 700; color: #1F2617; border-bottom: 0; }
.rp-muted { color: #8a8d7e; }
/* Period Summary (screen only; the PDF and CSV have their own layout). */
.rp-ps-sub { font-size: 12px; font-weight: 400; color: #5C6152; margin: 2px 0 0; }
/* Two boxes side by side, always the same height (the grid stretches both to the taller). */
.rp-ps-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: stretch; margin-top: 4px; }
.rp-ps-section { display: flex; flex-direction: column; border: 1px solid #E3E0D7; border-radius: 12px; padding: 14px 18px 6px; background: #fff; }
.rp-ps-heading { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: #5C6152; margin: 0; }
.rp-ps-heading.rp-ps-subhead { margin-top: 16px; }
.rp-ps-row { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; padding: 10px 0; border-bottom: 1px solid #F0EDE6; font-size: 14.5px; }
.rp-ps-row.rp-ps-last { border-bottom: 0; }
.rp-ps-row.rp-ps-indent { padding-left: 14px; }
.rp-ps-label { font-weight: 400; color: #3A4030; }
.rp-ps-value { font-weight: 500; color: #1F2617; font-variant-numeric: tabular-nums; white-space: nowrap; }
.rp-ps-right { display: inline-flex; align-items: baseline; gap: 10px; }
.rp-ps-row.rp-ps-total { border-top: 1px solid #D6D2C6; border-bottom: 0; }
.rp-ps-row.rp-ps-total + .rp-ps-row { border-top: 1px solid #F0EDE6; }
.rp-ps-row.rp-ps-total .rp-ps-label,
.rp-ps-row.rp-ps-total .rp-ps-value { font-weight: 600; color: #1F2617; }
.rp-ps-row.rp-ps-profit .rp-ps-label,
.rp-ps-row.rp-ps-profit .rp-ps-value { color: #2F5A27; }
.rp-pill { display: inline-block; padding: 2px 8px; border-radius: 999px; background: #EAF1E3; color: #2F5A27; font-size: 12px; font-weight: 600; line-height: 18px; white-space: nowrap; }
.rp-ps-note { margin: auto 0 0; padding: 10px 0 8px; font-size: 12px; color: #5C6152; line-height: 1.5; }
.rp-ps-note + .rp-ps-note { margin-top: 0; padding-top: 0; }
@media (max-width: 899.98px) { .rp-ps-grid { grid-template-columns: 1fr; } }
.rp-dup { display: inline-block; margin-left: 4px; padding: 1px 6px; border-radius: 999px; background: #FDE8E8; color: #8A1C1C; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; vertical-align: middle; }
/* Inventory Value */
.rp-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin-bottom: 12px; }
.rp-stat { background: var(--card-bg, #fff); border: 1px solid #E3E0D7; border-radius: 12px; padding: 16px 18px; }
.rp-stat-label { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: #5C6152; margin: 0 0 6px; }
.rp-stat-value { font-size: 24px; font-weight: 600; color: #1F2617; font-variant-numeric: tabular-nums; margin: 0; }
.rp-stat-sub { font-size: 12px; color: #5C6152; margin: 4px 0 0; }
.rp-stat.rp-stat-good .rp-stat-value { color: #2F5A27; }
.rp-inv-counts { color: #5C6152; font-size: 13px; margin: 0 0 16px; }
@media (max-width: 899.98px) { .rp-stats { grid-template-columns: 1fr; } }
</style>

<div class="page-wrap">
    <nav class="rp-tabs" aria-label="Report type">
        <?php foreach (AccountingReports::TYPES as $key => $label): ?>
            <a class="rp-tab<?= $type === $key ? ' active' : '' ?>" href="<?= esc($tabLink($key), 'attr') ?>"<?= $type === $key ? ' aria-current="page"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php $exports = '<div class="rp-exports">'
        . '<a class="btn btn-outline-secondary rp-btn-secondary" href="' . site_url('admin/reports/pdf') . '?' . esc($current, 'attr') . '"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Export PDF</a>'
        . '<a class="btn btn-outline-secondary rp-btn-secondary" href="' . site_url('admin/reports/csv') . '?' . esc($current, 'attr') . '"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export CSV</a>'
        . '</div>'; ?>

    <?php if ($dated): ?>
        <?php
        $rangeName = AccountingReports::presetLabel($from, $to);
        $custom    = $rangeName === 'Custom range';
        ?>
        <?php /* One date-range button. A preset applies at once (a link; the server fills the dates).
                 "Custom range…" shows From, To and Show beside the button; they stay visible while a
                 custom range is loaded (typed dates that match no preset count as custom). */ ?>
        <form method="get" action="<?= site_url('admin/reports') ?>" class="rp-filter" id="rpFilter">
            <input type="hidden" name="type" value="<?= esc($type, 'attr') ?>">
            <input type="hidden" name="group" value="<?= esc($group, 'attr') ?>">
            <div class="dropdown rp-range">
                <button type="button" class="btn btn-outline-secondary rp-btn-secondary dropdown-toggle" id="rpRange" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="true">
                    <i class="bi bi-calendar3" aria-hidden="true"></i> <span id="rpRangeName"><?= esc($rangeName) ?></span><span class="rp-range-dates" id="rpRangeDates"> &middot; <?= esc($shortDates($from, $to)) ?></span>
                </button>
                <ul class="dropdown-menu" aria-labelledby="rpRange" id="rpRangeMenu">
                    <?php foreach (AccountingReports::presets() as $key => $p): ?>
                        <?php $on = $p['from'] === $from && $p['to'] === $to; ?>
                        <li><a class="dropdown-item<?= $on ? ' active' : '' ?>" data-preset="<?= esc($key, 'attr') ?>" data-from="<?= esc($p['from'], 'attr') ?>" data-to="<?= esc($p['to'], 'attr') ?>"
                               href="<?= site_url('admin/reports') . '?' . esc($query(['from' => $p['from'], 'to' => $p['to']] + $base), 'attr') ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= esc($p['label']) ?></a></li>
                    <?php endforeach; ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><button type="button" class="dropdown-item<?= $custom ? ' active' : '' ?>" data-preset="custom" id="rpCustomItem"<?= $custom ? ' aria-current="true"' : '' ?>>Custom range…</button></li>
                </ul>
            </div>
            <div class="rp-custom" id="rpCustom"<?= $custom ? '' : ' hidden' ?>>
                <div><label for="rpFrom">From</label><input type="date" id="rpFrom" name="from" value="<?= esc($from, 'attr') ?>" required></div>
                <div><label for="rpTo">To</label><input type="date" id="rpTo" name="to" value="<?= esc($to, 'attr') ?>" required></div>
                <button type="submit" class="btn btn-success">Show</button>
            </div>
            <?= $exports ?>
        </form>
        <script>
        // "Custom range…": show From, To and Show (no reload yet) and move focus to From.
        (() => {
            const item = document.getElementById('rpCustomItem');
            const box = document.getElementById('rpCustom');
            item.addEventListener('click', () => {
                box.hidden = false;
                document.getElementById('rpRangeName').textContent = 'Custom range';
                document.querySelectorAll('#rpRangeMenu .dropdown-item').forEach((el) => {
                    el.classList.toggle('active', el === item);
                    el.toggleAttribute('aria-current', el === item);
                });
                setTimeout(() => document.getElementById('rpFrom').focus(), 0);
            });
        })();
        </script>
    <?php else: ?>
        <div class="rp-filter" id="rpAsOf">
            <span class="rp-asof"><i class="bi bi-clock" aria-hidden="true"></i> As of now &middot; <?= esc(date('M j, Y g:i A', strtotime($report['as_of']))) ?></span>
            <?= $exports ?>
        </div>
    <?php endif; ?>

    <?php if ($type === 'sales'): ?>
        <?php $groups = array_column($report['groups'], null, 'key'); $rows = $report['rows']; ?>
        <div class="page-panel">
            <div class="rp-card-head">
                <div>
                    <p class="rp-period"><strong><?= esc(AccountingReports::TYPES[$type]) ?></strong> &middot; <?= esc($periodText) ?></p>
                    <p class="rp-caption"><?= esc($journalCaption('Every receipt in order')) ?></p>
                </div>
                <?= $groupBy() ?>
            </div>
            <div class="data-table-wrap">
                <table class="data-table rp-table" id="salesJournal">
                    <thead>
                        <tr><th>Receipt No.</th><th>OR No.</th><th>Date &amp; Time</th><th>Cashier</th><th class="num">Gross (₱)</th><th class="num">Discount (₱)</th><th class="num">Net (₱)</th><th class="num">Cash (₱)</th><th class="num">GCash (₱)</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($rows === []): ?>
                            <tr><td colspan="9" class="text-center py-4 rp-muted">No sales in this period.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $i => $r): ?>
                            <?php $strike = $r['voided'] !== null ? ' style="text-decoration:line-through;color:#8a8a8a"' : ''; ?>
                            <tr class="rp-row<?= $r['voided'] !== null ? ' rp-voided' : '' ?>">
                                <td>#<?= esc($r['receipt_no']) ?><?= view('partials/_void_label', ['voidLabel' => $r['voided']]) ?></td>
                                <td><?= $r['or_number'] !== null ? esc($r['or_number']) : '—' ?><?php if (! empty($r['duplicate'])): ?> <span class="rp-dup" title="This OR number is on more than one receipt">duplicate</span><?php endif; ?></td>
                                <td><?= esc(date('M j, Y', strtotime($r['date']))) ?> <?= esc($r['time']) ?></td>
                                <td><?= esc($r['cashier'] !== '' ? $r['cashier'] : '—') ?></td>
                                <td class="num"<?= $strike ?>><?= $num($r['gross']) ?></td>
                                <td class="num"<?= $strike ?>><?= $num($r['discount']) ?></td>
                                <td class="num"<?= $strike ?>><?= $num($r['net']) ?></td>
                                <td class="num"<?= $strike ?>><?= $num($r['cash']) ?></td>
                                <td class="num"<?= $strike ?>><?= $num($r['gcash']) ?></td>
                            </tr>
                            <?php if (! isset($rows[$i + 1]) || $rows[$i + 1]['group'] !== $r['group']): ?>
                                <?php $d = $groups[$r['group']]; ?>
                                <tr class="rp-sub" data-group="<?= esc($d['key'], 'attr') ?>">
                                    <td colspan="4">Subtotal &middot; <?= esc(AccountingReports::subtotalLabel($group, $d['label'])) ?> (<?= $plural((int) $d['count'], 'receipt', 'receipts') ?>)</td>
                                    <td class="num"><?= $num($d['gross']) ?></td><td class="num"><?= $num($d['discount']) ?></td><td class="num"><?= $num($d['net']) ?></td><td class="num"><?= $num($d['cash']) ?></td><td class="num"><?= $num($d['gcash']) ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php $t = $report['total']; ?>
                        <tr class="rp-total" id="salesTotal">
                            <td colspan="4">Period total (<?= $plural((int) $t['count'], 'receipt', 'receipts') ?>)</td>
                            <td class="num"><?= $num($t['gross']) ?></td><td class="num"><?= $num($t['discount']) ?></td><td class="num"><?= $num($t['net']) ?></td><td class="num"><?= $num($t['cash']) ?></td><td class="num"><?= $num($t['gcash']) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($type === 'purchases'): ?>
        <?php $groups = array_column($report['groups'], null, 'key'); $rows = $report['rows']; ?>
        <div class="page-panel">
            <div class="rp-card-head">
                <div>
                    <p class="rp-period"><strong><?= esc(AccountingReports::TYPES[$type]) ?></strong> &middot; <?= esc($periodText) ?></p>
                    <p class="rp-caption"><?= esc($journalCaption('Every order received, by date')) ?></p>
                </div>
                <?= $groupBy() ?>
            </div>
            <div class="data-table-wrap">
                <table class="data-table rp-table" id="purchasesJournal">
                    <thead>
                        <tr><th>PO No.</th><th>DR No.</th><th>Supplier</th><th>Date Received</th><th class="num">Items</th><th class="num">Amount (₱)</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($rows === []): ?>
                            <tr><td colspan="6" class="text-center py-4 rp-muted">No orders were received in this period.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr class="rp-row">
                                <td><?= esc($r['po_number'] ?? '—') ?></td>
                                <td><?= esc($r['dr_number'] ?? '—') ?></td>
                                <td><?= esc($r['supplier'] !== '' ? $r['supplier'] : '—') ?></td>
                                <td><?= esc(date('M j, Y', strtotime($r['received']))) ?></td>
                                <td class="num"><?= (int) $r['items'] ?></td>
                                <td class="num"><?= $num($r['amount']) ?></td>
                            </tr>
                            <?php if (! isset($rows[$i + 1]) || $rows[$i + 1]['group'] !== $r['group']): ?>
                                <?php $g = $groups[$r['group']]; ?>
                                <tr class="rp-sub" data-group="<?= esc($g['key'], 'attr') ?>">
                                    <td colspan="4">Subtotal &middot; <?= esc(AccountingReports::subtotalLabel($group, $g['label'])) ?> (<?= $plural((int) $g['count'], 'order', 'orders') ?>)</td>
                                    <td class="num"></td>
                                    <td class="num"><?= $num($g['amount']) ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <tr class="rp-total" id="purchasesTotal">
                            <td colspan="4">Period total (<?= $plural((int) $report['total']['count'], 'order', 'orders') ?>)</td>
                            <td class="num"></td>
                            <td class="num"><?= $num($report['total']['amount']) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($type === 'summary'): ?>
        <?php
        // One row: [label, value, extra classes, something shown before the value (the margin pill)].
        // 'rp-ps-last' drops the line under a group's last row.
        $psRow = static fn (string $label, string $value, string $cls = '', string $before = ''): string =>
            '<div class="rp-ps-row' . ($cls !== '' ? ' ' . $cls : '') . '"><span class="rp-ps-label">' . esc($label) . '</span>'
            . ($before !== '' ? '<span class="rp-ps-right">' . $before . '<span class="rp-ps-value">' . esc($value) . '</span></span>' : '<span class="rp-ps-value">' . esc($value) . '</span>')
            . '</div>';
        $L      = AccountingReports::SUMMARY_LINES;
        $notes  = array_filter([AccountingReports::estimatedNote($report), AccountingReports::noCostNote($report)]);
        $pill   = $report['margin'] !== null ? '<span class="rp-pill" id="rpMargin">' . esc(AccountingReports::marginText($report['margin'])) . ' margin</span>' : '';
        $first  = ['day' => 'Day', 'week' => 'Week (Mon – Sun)', 'month' => 'Month'][$group];
        ?>
        <div class="page-panel">
            <div class="rp-card-head">
                <div>
                    <p class="rp-period"><strong><?= esc(AccountingReports::TYPES[$type]) ?></strong> &middot; <?= esc($periodText) ?></p>
                    <p class="rp-ps-sub"><?= esc(AccountingReports::SUMMARY_LABEL) ?></p>
                </div>
            </div>
            <div class="rp-ps-grid" id="periodSummary">
                <section class="rp-ps-section" aria-labelledby="rpPsSales">
                    <h2 class="rp-ps-heading" id="rpPsSales">Sales and profit</h2>
                    <?= $psRow($L['sales'], $peso($report['sales'])) ?>
                    <?= $psRow($L['discounts'], $peso($report['discounts'])) ?>
                    <?= $psRow($L['net_sales'], $peso($report['net_sales']), 'rp-ps-total') ?>
                    <?= $psRow($L['cogs'], $peso($report['cogs'])) ?>
                    <?php if (AccountingReports::hasNoCost($report)): ?>
                        <?= $psRow($L['no_cost'], $peso($report['no_cost_sales'])) ?>
                    <?php endif; ?>
                    <?= $psRow($L['gross_profit'], $peso($report['gross_profit']), 'rp-ps-total rp-ps-profit rp-ps-last', $pill) ?>
                    <?php foreach ($notes as $note): ?>
                        <p class="rp-ps-note"><?= esc($note) ?></p>
                    <?php endforeach; ?>
                </section>
                <section class="rp-ps-section" aria-labelledby="rpPsReceived">
                    <h2 class="rp-ps-heading" id="rpPsReceived">Net sales received as</h2>
                    <?= $psRow($L['cash'], $peso($report['cash']), 'rp-ps-indent') ?>
                    <?= $psRow($L['gcash'], $peso($report['gcash']), 'rp-ps-indent rp-ps-last') ?>
                    <h2 class="rp-ps-heading rp-ps-subhead" id="rpPsPurchases">Purchases</h2>
                    <?= $psRow($L['purchases'], $peso($report['purchases']), 'rp-ps-last rp-ps-total-value') ?>
                    <h2 class="rp-ps-heading rp-ps-subhead" id="rpPsCounts">Counts</h2>
                    <?= $psRow($L['receipts'], number_format($report['receipts'])) ?>
                    <?= $psRow($L['orders'], number_format($report['orders']), 'rp-ps-last') ?>
                </section>
            </div>
        </div>

        <div class="page-panel mt-3" id="summaryBreakdownCard">
            <div class="rp-card-head">
                <div>
                    <p class="rp-period"><strong>Breakdown by <?= esc($group) ?></strong> &middot; <?= esc($periodText) ?></p>
                    <p class="rp-caption"><?= esc(AccountingReports::GROUP_CAPTIONS[$group]) ?></p>
                </div>
                <?= $groupBy() ?>
            </div>
            <div class="data-table-wrap">
                <table class="data-table rp-table" id="summaryBreakdown">
                    <thead>
                        <tr><th><?= esc($first) ?></th><th class="num">Receipts</th><th class="num">Net sales (₱)</th><th class="num">Cost of items sold (₱)</th><th class="num">Gross profit (₱)</th><th class="num">Margin</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($report['breakdown'] === []): ?>
                            <tr><td colspan="6" class="text-center py-4 rp-muted">No sales in this period.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($report['breakdown'] as $b): ?>
                            <tr class="rp-row" data-group="<?= esc($b['key'], 'attr') ?>">
                                <td><?= esc($b['label']) ?></td>
                                <td class="num"><?= number_format($b['receipts']) ?></td>
                                <td class="num"><?= $num($b['net_sales']) ?></td>
                                <td class="num"><?= $num($b['cogs']) ?></td>
                                <td class="num"><?= $num($b['gross_profit']) ?></td>
                                <td class="num"><?= esc(AccountingReports::marginText($b['margin'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="rp-total" id="breakdownTotal">
                            <td>Total</td>
                            <td class="num"><?= number_format($report['receipts']) ?></td>
                            <td class="num"><?= $num($report['net_sales']) ?></td>
                            <td class="num"><?= $num($report['cogs']) ?></td>
                            <td class="num"><?= $num($report['gross_profit']) ?></td>
                            <td class="num"><?= esc(AccountingReports::marginText($report['margin'])) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    <?php else: ?>
        <?php $v = $report; ?>
        <div class="rp-stats" id="inventoryCards">
            <div class="rp-stat" id="invAtCost"><p class="rp-stat-label">Value at cost</p><p class="rp-stat-value"><?= $peso($v['at_cost']) ?></p><p class="rp-stat-sub">Pieces in stock &times; unit cost</p></div>
            <div class="rp-stat" id="invAtPrice"><p class="rp-stat-label">Value at selling price</p><p class="rp-stat-value"><?= $peso($v['at_price']) ?></p><p class="rp-stat-sub">Pieces in stock &times; selling price</p></div>
            <div class="rp-stat rp-stat-good" id="invDifference"><p class="rp-stat-label">Difference</p><p class="rp-stat-value"><?= $peso($v['difference']) ?></p><p class="rp-stat-sub">If everything sold at today's prices</p></div>
        </div>
        <p class="rp-inv-counts" id="inventoryCounts"><?= esc(AccountingReports::inventoryCounts($v)) ?></p>

        <div class="page-panel">
            <div class="rp-card-head">
                <p class="rp-period"><strong>Inventory value by category</strong> &middot; as of <?= esc(date('M j, Y g:i A', strtotime($v['as_of']))) ?></p>
            </div>
            <div class="data-table-wrap">
                <table class="data-table rp-table" id="inventoryByCategory">
                    <thead>
                        <tr><th>Category</th><th class="num">Pieces in stock</th><th class="num">Value at cost (₱)</th><th class="num">Value at selling price (₱)</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($v['categories'] === []): ?>
                            <tr><td colspan="4" class="text-center py-4 rp-muted">Nothing is in stock.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($v['categories'] as $c): ?>
                            <tr class="rp-row">
                                <td><?= esc($c['category']) ?></td>
                                <td class="num"><?= number_format($c['pieces']) ?></td>
                                <td class="num"><?= $num($c['at_cost']) ?></td>
                                <td class="num"><?= $num($c['at_price']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="rp-total" id="inventoryTotal">
                            <td>Total</td>
                            <td class="num"><?= number_format($v['pieces']) ?></td>
                            <td class="num"><?= $num($v['at_cost']) ?></td>
                            <td class="num"><?= $num($v['at_price']) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
