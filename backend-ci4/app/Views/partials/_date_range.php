<?php
/**
 * The date-range button (Reports, Auditing > Stock Card). One button with the presets (Today, This week,
 * This month, Last month, This year) and "Custom range…", which shows From, To and Show beside it. A
 * preset applies at once (a link; the server fills the dates); typed dates that match no preset count
 * as custom and keep the boxes visible.
 *
 * @var string                $action   the page the form and the preset links go to
 * @var string                $from     Y-m-d
 * @var string                $to       Y-m-d
 * @var array<string, string> $base     query kept by the preset links (from / to are replaced)
 * @var array<string, string> $hidden   hidden inputs of the form (sent with a custom range)
 * @var string                $exports  HTML at the right end of the row (Export PDF / CSV)
 * @var string                $before   optional HTML before the button (inside the form)
 *
 * The form's children are, in order: the hidden inputs, $before, the button, the custom boxes, $exports.
 * The generic row rules (.rp-filter, .rp-exports, .rp-btn-secondary) belong to the page.
 */
use App\Libraries\AccountingReports;

$before    = $before ?? '';
$hidden    = $hidden ?? [];
$rangeName = AccountingReports::presetLabel($from, $to);
$custom    = $rangeName === 'Custom range';

/** The button's short dates: "Nov 23", "Nov 1 – 30", "Nov 30 – Dec 6"; the year only when not this year. */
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
?>
<style>
.rp-filter label { display: block; font-size: 12px; font-weight: 500; color: #5C6152; margin-bottom: 4px; }
.rp-filter input[type=date] { height: 40px; padding: 0 10px; font-size: 14px; border: 1px solid #ccc; border-radius: var(--radius-control); }
/* From, To and Show: hidden for a preset, beside the date-range button for a custom range. */
.rp-custom { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; }
.rp-custom[hidden] { display: none; }
.rp-filter .btn.btn-success { padding: 0 18px; font-size: 14px; font-weight: 600; }
.rp-range-dates { color: #5C6152; font-weight: 400; }
/* The date-range menu */
.rp-range .dropdown-menu { min-width: 180px; padding: 6px; border: 1px solid #E3E0D7; border-radius: 10px; box-shadow: 0 8px 24px rgba(31, 38, 23, .12); }
.rp-range .dropdown-item { border-radius: 6px; padding: 7px 10px; font-size: 13px; color: #1F2617; }
.rp-range .dropdown-item:hover, .rp-range .dropdown-item:focus { background: #F2F0EA; color: #1F2617; }
.rp-range .dropdown-item.active { background: #E4EFDF; color: #2F5A27; font-weight: 500; }
.rp-range .dropdown-divider { margin: 6px 4px; border-color: #E3E0D7; opacity: 1; }
</style>
<form method="get" action="<?= esc($action, 'attr') ?>" class="rp-filter" id="rpFilter">
    <?php foreach ($hidden as $name => $value): ?>
    <input type="hidden" name="<?= esc($name, 'attr') ?>" value="<?= esc((string) $value, 'attr') ?>">
    <?php endforeach; ?>
    <?= $before ?>
    <div class="dropdown rp-range">
        <button type="button" class="btn btn-outline-secondary rp-btn-secondary dropdown-toggle" id="rpRange" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="true">
            <i class="bi bi-calendar3" aria-hidden="true"></i> <span id="rpRangeName"><?= esc($rangeName) ?></span><span class="rp-range-dates" id="rpRangeDates"> &middot; <?= esc($shortDates($from, $to)) ?></span>
        </button>
        <ul class="dropdown-menu" aria-labelledby="rpRange" id="rpRangeMenu">
            <?php foreach (AccountingReports::presets() as $key => $p): ?>
                <?php $on = $p['from'] === $from && $p['to'] === $to; ?>
                <li><a class="dropdown-item<?= $on ? ' active' : '' ?>" data-preset="<?= esc($key, 'attr') ?>" data-from="<?= esc($p['from'], 'attr') ?>" data-to="<?= esc($p['to'], 'attr') ?>"
                       href="<?= esc($action, 'attr') . '?' . esc(http_build_query(['from' => $p['from'], 'to' => $p['to']] + $base), 'attr') ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= esc($p['label']) ?></a></li>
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
