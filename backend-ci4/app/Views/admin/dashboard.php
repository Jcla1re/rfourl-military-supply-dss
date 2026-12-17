<?php // app/Views/admin/dashboard.php ?>
<?= $this->extend('layouts/admin_layout') ?>
<?= $this->section('content') ?>

<style>
/* The page's width comes from the window, never from its content (same fix as Sales & Demand Trends'
   .ta-page). Without it, Chart.js's fixed-px canvas held the main panel wide after the sidebar was
   expanded: the page overflowed and the banner, This Month card and legend were cut off on the right.
   .page-wrap is a normal block in .main-scroll, so it still fills the panel's full width. */
.page-wrap.dash-page { contain: inline-size; }

/* Reorder banner. Red when items need reordering; a thin ring pulses around it only when something is
   out of stock; calm grey when everything below its reorder point is already on order. */
.dash-alert {
    background: #FDF3F1;
    border: 2px solid #E9A59B;
    border-radius: var(--radius-card);
    padding: 16px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 20px;
    box-shadow: 0 2px 6px rgba(192, 57, 43, .06);
}
.dash-alert .icon {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    background: #C0392B; color: #FFFFFF; font-size: 22px; /* solid, no border */
}
.dash-alert .title { font-weight: 600; font-size: 16px; color: #7A2020; line-height: 1.35; }
.dash-alert .sub { font-weight: 400; font-size: 14px; color: #8E3A30; }
.dash-alert--calm { background: #fff; border-color: #E2DFD6; box-shadow: none; }
.dash-alert--calm .icon { background: #6B6F60; }
.dash-alert--calm .title { color: #1F2617; }
.dash-alert--calm .sub { color: #5C6152; }
.dash-alert--urgent { animation: dashAlertRing 2.2s ease infinite; }

/* Review Alerts: solid red when something needs reordering, a quiet outline in the calm state.
   Colours go through Bootstrap's own .btn variables, so hover/active/focus all follow them. */
.dash-alert-btn {
    --bs-btn-padding-x: 18px; --bs-btn-padding-y: 8px; --bs-btn-font-weight: 600; --bs-btn-border-width: 1.5px;
    --bs-btn-bg: #C0392B; --bs-btn-color: #fff; --bs-btn-border-color: #C0392B;
    --bs-btn-hover-bg: #A93226; --bs-btn-hover-color: #fff; --bs-btn-hover-border-color: #A93226;
    --bs-btn-active-bg: #A93226; --bs-btn-active-color: #fff; --bs-btn-active-border-color: #A93226;
    white-space: nowrap;
}
.dash-alert-btn--outline {
    --bs-btn-bg: #fff; --bs-btn-color: #1F2617; --bs-btn-border-color: #B5AF9E;
    --bs-btn-hover-bg: #F5F3EE; --bs-btn-hover-color: #1F2617; --bs-btn-hover-border-color: #8A8D7E;
    --bs-btn-active-bg: #F5F3EE; --bs-btn-active-color: #1F2617; --bs-btn-active-border-color: #8A8D7E;
}
/* Keyboard focus: a white gap and a ring in the button's own colour (beats the theme's green ring). */
.dash-alert .dash-alert-btn:focus-visible:not(#focus-boost) {
    background-color: var(--bs-btn-bg); color: var(--bs-btn-color); border-color: var(--bs-btn-border-color);
    box-shadow: 0 0 0 2px #fff, 0 0 0 5px rgba(192, 57, 43, .45);
}
.dash-alert .dash-alert-btn--outline:focus-visible:not(#focus-boost) { box-shadow: 0 0 0 2px #fff, 0 0 0 5px rgba(74, 103, 65, .45); }
/* Pulse ring: moves out 6px from the edge while fading, then comes back. Only the shadow animates, so nothing
   shifts and the border keeps its colour; the page's 24px padding leaves room for the ring. */
@keyframes dashAlertRing {
    0%, 100% { box-shadow: 0 0 0 0 rgba(192, 57, 43, .25); }
    50%      { box-shadow: 0 0 0 6px rgba(192, 57, 43, 0); }
}
@media (prefers-reduced-motion: reduce) {
    .dash-alert--urgent { animation: none; }
}

/* Stat cards (no icons, like the Sales & Demand Trends summary cards): label top-left, the number,
   an optional line under it. */
.dash-stat {
    background: #fff;
    border-radius: var(--radius-card);
    padding: 18px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06);
    height: 100%;
    text-decoration: none;
    color: inherit;
    transition: box-shadow 0.15s ease;
}
.dash-stat .label { color: #5C6152; font-size: 16px; font-weight: 500; line-height: 1.5; }

/* Clickable cards: a grey chevron top-right of the label row; on hover a border (an inset ring, so the
   card's size never changes), a soft shadow and the chevron darkens and nudges right. The text keeps its
   own colours: no link blue, no underline. */
a.dash-stat { position: relative; transition: box-shadow .15s ease; }
a.dash-stat, a.dash-stat:hover, a.dash-stat:focus { color: inherit; text-decoration: none; }
a.dash-stat .label { padding-right: 22px; } /* room for the chevron */
a.dash-stat .chev {
    position: absolute; top: 18px; right: 18px;
    font-size: 18px; line-height: 24px; color: #8A8D7E;
    transition: color .15s ease, transform .15s ease;
}
a.dash-stat:hover { box-shadow: inset 0 0 0 1px #B5AF9E, 0 4px 14px rgba(44, 58, 30, .08); cursor: pointer; }
a.dash-stat:hover .chev { color: #1F2617; transform: translateX(2px); }
/* Keyboard focus: the page's green ring (as on inputs and buttons), plus the green edge. */
a.dash-stat:focus-visible:not(#focus-boost) { outline: none; box-shadow: inset 0 0 0 1px #4A6741, 0 0 0 3px rgba(74, 103, 65, .18); }
@media (prefers-reduced-motion: reduce) {
    a.dash-stat .chev { transition: none; }
    a.dash-stat:hover .chev { transform: none; }
}
.dash-stat .value { font-size: 32px; font-weight: 600; line-height: 1.1; font-variant-numeric: tabular-nums; }
.dash-stat .value .unit { font-size: 14px; font-weight: 500; color: #5C6152; margin-left: 4px; }
/* This Month: the amount left, its pill right on the same row (below it only when the amount is too long). */
.dash-stat .value-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
.dash-stat .foot { font-size: 14px; font-weight: 400; color: #5C6152; }
.dash-pill { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 500; line-height: 1.5; white-space: nowrap; flex-shrink: 0; }
.dash-pill.up   { background: #E6F1E4; color: #2f6431; }
.dash-pill.down { background: #F8E9E9; color: var(--accent-maroon); }
.dash-pill.same { background: #EEEEEA; color: #5C6152; }

.chart-card {
    background: #fff;
    border-radius: var(--radius-card);
    padding: 20px 22px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06);
    height: 100%;
}
.chart-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px 20px; margin-bottom: 24px; }
.chart-head h2 { font-weight: 600; font-size: 18px; margin: 0; }

/* The chart's own legend (Chart.js's is off): buttons that hide/show a line. */
.chart-legend { display: flex; flex-wrap: wrap; gap: 4px 16px; }
.chart-legend button {
    display: inline-flex; align-items: center; gap: 8px;
    background: none; border: 0; padding: 4px 2px; border-radius: 6px;
    font-size: 14px; color: #5C6152; cursor: pointer;
}
.chart-legend button:focus-visible { outline: 2px solid #3d5230; outline-offset: 2px; }
.chart-legend .swatch { display: inline-block; width: 24px; height: 3px; border-radius: 2px; flex-shrink: 0; }
.chart-legend .swatch.solid  { background: #3d5230; }
.chart-legend .swatch.dashed { background: repeating-linear-gradient(90deg, #9C998F 0 5px, transparent 5px 10px); }
.chart-legend button[aria-pressed="false"] { opacity: .5; }
.chart-legend button[aria-pressed="false"] .text { text-decoration: line-through; }

/* The chart fills this box (maintainAspectRatio: false): a fixed height, so it doesn't collapse to a thin
   strip on a phone. 310px is the height it had on desktop (1540px window) with the old fixed aspect ratio. */
.sales-chart-wrap { position: relative; width: 100%; min-width: 0; height: 310px; }
@media (max-width: 575.98px) {
    .sales-chart-wrap { height: 240px; }
}
/* Centred on the plot area (not the whole canvas): the chart's centerEmptyBox plugin sets left/top
   from chart.chartArea; 50%/50% is only the starting point before the chart has laid out. */
.sales-chart-empty {
    position: absolute; left: 50%; top: 50%;
    transform: translate(-50%, -50%);
    pointer-events: none;
}
.sales-chart-empty .box {
    background: #fff; border: 1px solid #E8E5DC; border-radius: 10px;
    padding: 12px 18px; text-align: center; font-size: 13px; font-weight: 400; color: #5C6152;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
}
.sales-chart-empty .box strong { display: block; color: #1f2617; font-size: 14px; font-weight: 500; }
</style>

<div class="page-wrap dash-page">

    <?php
        $needs      = (int) ($reorderSummary['needs'] ?? 0);
        $onOrder    = (int) ($reorderSummary['on_order'] ?? 0);
        $outOfStock = (int) ($reorderSummary['out_of_stock'] ?? 0);
        $atRop      = (int) ($reorderSummary['at_reorder_point'] ?? 0);
    ?>
    <?php if ($needs > 0 || $onOrder > 0): ?>
    <?php
        if ($needs > 0) {
            $parts = [];
            if ($outOfStock > 0) { $parts[] = $outOfStock . ' out of stock'; }
            if ($atRop > 0)      { $parts[] = $atRop . ' at reorder point'; }
            if ($onOrder > 0)    { $parts[] = $onOrder . ' already ordered'; }
            $bannerTitle = $needs . ' item' . ($needs === 1 ? '' : 's') . ' need' . ($needs === 1 ? 's' : '') . ' reordering';
            $bannerSub   = implode(' · ', $parts);
            $bannerClass = $outOfStock > 0 ? 'dash-alert--urgent' : '';
        } else {
            // Everything below its reorder point is already on order: nothing to do but wait.
            $bannerTitle = 'No items need reordering';
            $bannerSub   = $onOrder === 1
                ? '1 item below its reorder point is already on order.'
                : $onOrder . ' items below their reorder point are already on order.';
            $bannerClass = 'dash-alert--calm';
        }
    ?>
    <div class="dash-alert <?= $bannerClass ?>">
        <div class="d-flex align-items-center gap-3">
            <span class="icon" aria-hidden="true"><i class="bi <?= $needs > 0 ? 'bi-exclamation-triangle' : 'bi-truck' ?>"></i></span>
            <div>
                <div class="title"><?= esc($bannerTitle) ?></div>
                <div class="sub"><?= esc($bannerSub) ?></div>
            </div>
        </div>
        <a href="<?= site_url('admin/reorder-alerts') ?>" class="btn dash-alert-btn<?= $needs > 0 ? '' : ' dash-alert-btn--outline' ?>">Review Alerts</a>
    </div>
    <?php endif; ?>

    <?php
        $monthPill  = $monthPill ?? ['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''];
        $stockValue = (int) round((float) ($totalStock ?? 0));
        // The number counts up (count-up.js reads data-count); screen readers get the final figure once.
        $number = static fn (float $v, string $prefix = '') => '<span data-count="' . (int) round($v) . '"' . ($prefix !== '' ? ' data-prefix="' . $prefix . '"' : '') . ' aria-hidden="true">' . $prefix . number_format($v, 0) . '</span>'
            . '<span class="visually-hidden">' . $prefix . number_format($v, 0) . '</span>';
    ?>
    <div class="row g-3 mb-3">
        <div class="col-md-6 col-xl-3">
            <a href="<?= site_url('admin/inventory') ?>" class="dash-stat">
                <div class="label">Total Stock on Hand</div>
                <div class="value"><?= $number($stockValue) ?><span class="unit">unit<?= $stockValue === 1 ? '' : 's' ?></span></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
        <div class="col-md-6 col-xl-3">
            <a href="<?= site_url('admin/sales') . '?tab=receipts' ?>" class="dash-stat">
                <div class="label">Sales Today</div>
                <div class="value"><?= $number((float) ($salesToday ?? 0), '₱') ?></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
        <div class="col-md-6 col-xl-3">
            <a href="<?= site_url('admin/sales') . '?tab=receipts&date=' . date('Y-m-d', strtotime('-1 day')) ?>" class="dash-stat">
                <div class="label">Sales Yesterday</div>
                <div class="value"><?= $number((float) ($salesYesterday ?? 0), '₱') ?></div>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
        <div class="col-md-6 col-xl-3">
            <?php
                // Reports › Sales Journal for exactly the card's dates (1st → today): its period total uses the same
                // rules as the card (voided receipts left out, test sales counted). See AccountingReports::salesJournal().
                $monthFrom = $monthFrom ?? date('Y-m-01');
                $monthTo   = $monthTo ?? date('Y-m-d');
                $monthUrl  = site_url('admin/reports') . '?type=sales&from=' . $monthFrom . '&to=' . $monthTo;
            ?>
            <a href="<?= esc($monthUrl, 'attr') ?>" class="dash-stat" title="<?= esc($monthRange ?? '', 'attr') ?>">
                <div class="label">This Month</div>
                <div class="value-row">
                    <div class="value"><?= $number((float) ($monthTotal ?? 0), '₱') ?></div>
                    <span class="dash-pill <?= esc($monthPill['tone'], 'attr') ?>"><?= esc($monthPill['text']) ?></span>
                </div>
                <?php if (($monthPill['note'] ?? '') !== ''): ?><div class="foot"><?= esc($monthPill['note']) ?></div><?php endif; ?>
                <span class="chev" aria-hidden="true">›</span>
            </a>
        </div>
    </div>

    <?php
        $weekTotal     = array_sum(array_map('floatval', $weekData ?? []));
        $lastWeekTotal = array_sum(array_map('floatval', $lastWeekData ?? []));
        // Each line is named by its dates ("Dec 12–18" / "Dec 5–11"): "last" is easily read as "previous".
        $weekRange     = (string) ($weekRange ?? 'Last 7 days');
        $lastWeekRange = (string) ($lastWeekRange ?? 'Previous 7 days');
    ?>
    <div class="chart-card mb-3">
        <div class="chart-head">
            <h2>Sales, last 7 days</h2>
            <div class="chart-legend" id="weeklySalesLegend" aria-label="Show or hide a line">
                <button type="button" data-dataset="0" aria-pressed="true" aria-label="<?= esc('Last 7 days, ' . $weekRange, 'attr') ?>"><span class="swatch solid" aria-hidden="true"></span><span class="text"><?= esc($weekRange) ?></span></button>
                <button type="button" data-dataset="1" aria-pressed="true" aria-label="<?= esc('Previous 7 days, ' . $lastWeekRange, 'attr') ?>"><span class="swatch dashed" aria-hidden="true"></span><span class="text"><?= esc($lastWeekRange) ?></span></button>
            </div>
        </div>
        <div class="sales-chart-wrap">
            <canvas id="weeklySalesChart" role="img" aria-label="Line chart of sales for the last 7 days compared with the previous 7 days"></canvas>
            <?php if ($weekTotal == 0): ?>
                <div class="sales-chart-empty">
                    <div class="box">
                        <strong>No sales in the last 7 days</strong>
                        <?= $lastWeekTotal > 0
                            ? esc($lastWeekRange) . ': ₱' . number_format($lastWeekTotal, 0)
                            : 'None in the previous 7 days either.' ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="/assets/js/count-up.js"></script>
<script src="/assets/js/chart-reveal.js"></script>
<script>
// Sales, last 7 days: revealed left to right by revealPlugin
// (assets/js/chart-reveal.js), not Chart.js's per-point animation.
const weekPoints = <?= json_encode(array_values($weekData ?? [0, 0, 0, 0, 0, 0, 0])) ?>;
const weekDates = <?= json_encode(array_values($weekDates ?? [])) ?>;
const lastWeekDates = <?= json_encode(array_values($lastWeekDates ?? [])) ?>;
const weekDays = <?= json_encode(array_values($weekDays ?? [])) ?>;
const peso = value => '₱' + Number(value).toLocaleString('en-PH', { maximumFractionDigits: 0 });
const isToday = ctx => ctx.index === ctx.chart.data.labels.length - 1;

// Keeps the empty-week box (.sales-chart-empty) on the middle of the plot area. It only sets CSS on the
// box (no chart update, so no redraw loop); afterLayout runs again whenever the chart resizes.
const centerEmptyBox = {
    id: 'centerEmptyBox',
    afterLayout(chart) {
        const box = chart.canvas.parentNode.querySelector('.sales-chart-empty');
        const a   = chart.chartArea;
        if (! box || ! a) return;
        box.style.left = ((a.left + a.right) / 2) + 'px';
        box.style.top  = ((a.top + a.bottom) / 2) + 'px';
    }
};

const weeklySalesChart = new Chart(document.getElementById('weeklySalesChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($weekLabels ?? ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']) ?>,
        datasets: [
            {
                label: 'Last 7 days',
                data: weekPoints,
                borderColor: '#3d5230',
                borderWidth: 3,
                backgroundColor: 'transparent',
                tension: 0.3,
                pointRadius: 2
            },
            {
                label: 'Previous 7 days',
                data: <?= json_encode(array_values($lastWeekData ?? [0,0,0,0,0,0,0])) ?>,
                borderColor: '#9C998F',
                borderWidth: 2,
                borderDash: [5, 5],
                backgroundColor: 'transparent',
                tension: 0.3,
                pointRadius: 0
            }
        ]
    },
    options: {
        animation: false, // the left-to-right reveal plugin does the opening animation
        maintainAspectRatio: false, // fills .sales-chart-wrap (fixed height), width follows the card
        // A little room so today's point and its hover dot are never clipped at the right edge.
        layout: { padding: { right: 8 } },
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { display: false }, // the HTML legend beside the title (#weeklySalesLegend)
            tooltip: {
                callbacks: {
                    // Title: the weekday ("Monday", the same in both windows). Then one row per line with its own
                    // date and amount: "Mon, Dec 14  ₱3,100" / "Mon, Dec 7  ₱0".
                    title: items => items.length ? (weekDays[items[0].dataIndex] ?? items[0].label) : '',
                    label: ctx => {
                        const date = (ctx.datasetIndex === 1 ? lastWeekDates : weekDates)[ctx.dataIndex];
                        return date ? `${date}  ${peso(ctx.parsed.y)}` : `${ctx.dataset.label}: ${peso(ctx.parsed.y)}`;
                    },
                    // Each row's sample matches its line: solid green, dashed grey (as in the legend).
                    labelColor: ctx => ctx.datasetIndex === 1
                        ? { borderColor: '#9C998F', backgroundColor: '#fff', borderWidth: 2, borderDash: [2, 2] }
                        : { borderColor: '#3d5230', backgroundColor: '#3d5230', borderWidth: 2 }
                }
            }
        },
        scales: {
            // Never below zero; at least ₱1,000 tall so an empty week isn't a squashed line. Whole pesos, about 5 ticks.
            y: { min: 0, suggestedMax: 1000, grid: { color: '#eee' }, ticks: { maxTicksLimit: 6, precision: 0, callback: peso, color: '#6B6F63', font: { size: 12 } } },
            // Today (the last label) dark and semibold; the other days muted.
            // align 'inner': the last label ends at its point instead of being centred on it, so Chart.js
            // no longer reserves half of "Sun · today" as an empty strip right of the plot (the first
            // label starts at its point; the others stay centred).
            x: {
                grid: { display: false },
                ticks: {
                    align: 'inner',
                    color: ctx => isToday(ctx) ? '#1f2617' : '#6B6F63',
                    font: ctx => ({ size: 13, weight: isToday(ctx) ? '600' : '400' })
                }
            }
        }
    },
    plugins: [revealPlugin, centerEmptyBox]
});

// Legend buttons hide/show their line; the last line showing can't be hidden.
document.querySelectorAll('#weeklySalesLegend button').forEach(button => {
    button.addEventListener('click', () => {
        const index   = Number(button.dataset.dataset);
        const visible = weeklySalesChart.isDatasetVisible(index);
        const shown   = weeklySalesChart.data.datasets.filter((_, i) => weeklySalesChart.isDatasetVisible(i)).length;
        if (visible && shown <= 1) return;
        weeklySalesChart.setDatasetVisibility(index, ! visible);
        weeklySalesChart.update();
        button.setAttribute('aria-pressed', String(! visible));
    });
});

initCountUp('.dash-stat [data-count]');
</script>

<?= $this->endSection() ?>
