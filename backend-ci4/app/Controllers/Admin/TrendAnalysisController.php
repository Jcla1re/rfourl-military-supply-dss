<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\DemandProjection;
use App\Libraries\OrderSuggestion;
use App\Libraries\DssRunner;
use App\Libraries\DssValidation;
use App\Libraries\ProjectionValidation;
use App\Libraries\RealSales;
use App\Libraries\ReportReconciliation;
use App\Libraries\SupplierTrend;
use App\Libraries\TrendReport;
use App\Models\ClusterSegmentModel;
use App\Models\PdssComputationModel;
use App\Models\ProductModel;
use App\Models\SalesItemModel;
use App\Models\SalesTransactionModel;
use CodeIgniter\I18n\Time;

class TrendAnalysisController extends BaseController
{
    protected $salesTransactionModel;
    protected $salesItemModel;
    protected $productModel;
    protected $pdssComputationModel;

    public function __construct()
    {
        $this->salesTransactionModel = new SalesTransactionModel();
        $this->salesItemModel = new SalesItemModel();
        $this->productModel = new ProductModel();
        $this->pdssComputationModel = new PdssComputationModel();
    }

    private function buildData(): array
    {
        $year = (int) ($this->request->getGet('year') ?? date('Y'));
        $itemId = $this->request->getGet('item');
        $itemId = is_string($itemId) && $itemId !== '' ? $itemId : null; // ?item[]=x is not an item (no 500)

        $monthTotals = $this->monthlyTotals($year, $itemId);
        $monthTotalsPrev = $this->monthlyTotals($year - 1, $itemId);

        // Weekly chart: anchored to the latest actual sale date within the
        // selected year/item (not the server's real-world "today") — this
        // is historical/seeded data, so "today" often has no relationship
        // to whichever year or item is selected.
        $weekAsOf = $this->salesItemModel->maxSaleDateInYear($year, $itemId);
        $weekAsOf = $weekAsOf ? substr($weekAsOf, 0, 10) : "{$year}-12-31";

        $thisWeek = $this->weekSeries($weekAsOf, $itemId);
        $lastWeekEnd = (new \DateTime($weekAsOf))->modify('-7 days')->format('Y-m-d');
        $lastWeek = $this->weekSeries($lastWeekEnd, $itemId);

        // Active products plus anything that has sales history, so older items stay searchable
        // (any receipt, voided or not: this only decides which items can be picked).
        $products = $this->pickerProducts();

        $computations = [];
        foreach ($this->pdssComputationModel->latestPerItem() as $c) {
            $computations[$c['item_id']] = $c;
        }

        // Demand Variability panel: only the best-selling items for the
        // selected year (not every product ever computed), so the table
        // stays readable and relevant to the period being viewed.
        $topN = 8;
        $bestSellersThisYear = $this->salesItemModel->topSellers($topN, $year);
        $variability = [];
        foreach ($bestSellersThisYear as $row) {
            if (isset($computations[$row['item_id']])) {
                $c = $computations[$row['item_id']];
                $variability[] = [
                    'item_id' => $row['item_id'],
                    'item_name' => $row['item_name'] ?? $row['item_id'],
                    'avg_daily_demand' => $c['avg_daily_demand'],
                    'safety_stock' => $c['safety_stock'],
                ];
            }
        }

        // ABC classification card. The CLASS is the K-Means class saved by dss:run (see
        // ClusterSegmentModel::classByItem): nothing here works out a class of its own. The
        // list is every item sold in the selected year, ranked by sales value (best seller = 1)
        // with each item's share of that year's sales.
        $classByItem  = (new ClusterSegmentModel())->classByItem();
        $revenueRows  = $this->salesItemModel->revenueByItem($year);
        $totalRevenue = array_sum(array_column($revenueRows, 'revenue'));

        $abcClassTotals = ['A' => 0.0, 'B' => 0.0, 'C' => 0.0]; // sales share per class (PDF only)
        $abcItems = [];
        foreach ($revenueRows as $i => $row) {
            $revenue = (float) $row['revenue'];
            $pct     = $totalRevenue > 0 ? ($revenue / $totalRevenue) * 100 : 0;
            $class   = $classByItem[$row['item_id']] ?? null;

            if ($class !== null) {
                $abcClassTotals[$class] += $pct;
            }
            $name = $row['item_name'] ?? $row['item_id'];
            $size = trim((string) ($row['size'] ?? ''));
            $abcItems[] = [
                'rank' => $i + 1,
                'item_id' => $row['item_id'],
                'item_name' => $name,
                // Size variants are separate products, so show the size to tell them apart.
                'label' => $size !== '' ? "{$name} ({$size})" : $name,
                'code' => ($row['product_code'] ?? '') !== '' ? $row['product_code'] : $row['item_id'],
                'pct' => $pct,
                'class' => $class,
                'service_level' => $class !== null ? ClusterSegmentModel::SERVICE_LEVELS[$class] : null,
            ];
        }

        // Two rows can still read the same (no size on the product): those get their item code shown.
        $labelCounts = array_count_values(array_column($abcItems, 'label'));
        foreach ($abcItems as &$abcItem) {
            $abcItem['show_code'] = $labelCounts[$abcItem['label']] > 1;
        }
        unset($abcItem);

        // The PDF export keeps its short top-N list; the on-screen card lists every item ($abcItems).
        $abcTopItems = array_slice($abcItems, 0, $topN);

        // Per-class lists for the A / B / C tabs. Each keeps its overall sales rank. Items the
        // engine has not classified yet appear under All only, with a "run the DSS engine" note.
        $abcClassCounts = ['A' => 0, 'B' => 0, 'C' => 0];
        $abcByClass     = ['A' => [], 'B' => [], 'C' => []];
        $abcUnclassified = 0;
        foreach ($abcItems as $item) {
            if ($item['class'] === null) {
                $abcUnclassified++;
                continue;
            }
            $abcClassCounts[$item['class']]++;
            $abcByClass[$item['class']][] = $item;
        }

        // Demand Variability: show each item's K-Means class, highest daily demand first.
        foreach ($variability as &$v) {
            $v['class'] = $classByItem[$v['item_id']] ?? null;
        }
        unset($v);
        usort($variability, fn($a, $b) => (float) $b['avg_daily_demand'] <=> (float) $a['avg_daily_demand']);

        // On-screen Demand variability card: EVERY item sold in the selected year that has a PDSS
        // computation (the PDF keeps the shorter $variability list above). Highest daily demand
        // first; ties go to the larger safety stock, then the name.
        $variabilityAll = [];
        foreach ($abcItems as $it) {
            $c = $computations[$it['item_id']] ?? null;
            if ($c === null) {
                continue;
            }
            $variabilityAll[] = [
                'label' => $it['label'],
                'code' => $it['code'],
                'show_code' => $it['show_code'],
                'avg_daily_demand' => (float) $c['avg_daily_demand'],
                'safety_stock' => (float) $c['safety_stock'],
                'class' => $it['class'],
                'service_level' => $it['service_level'],
            ];
        }
        usort($variabilityAll, fn($a, $b) => [$b['avg_daily_demand'], $b['safety_stock'], strtolower($a['label'])]
            <=> [$a['avg_daily_demand'], $a['safety_stock'], strtolower($b['label'])]);
        foreach ($variabilityAll as $i => &$v) {
            $v['rank'] = $i + 1;
        }
        unset($v);

        // ---- Trend cards + chart presentation (derived from the data above) ----
        $thisYear = (int) date('Y');
        // The current year's line stops at the current month: future months
        // are left empty (null), not plotted as 0.
        $monthsSoFar = $year < $thisYear ? 12 : ($year === $thisYear ? (int) date('n') : 0);
        $annualSoFar = [];
        foreach ($monthTotals as $m => $total) {
            $annualSoFar[] = $m <= $monthsSoFar ? $total : null;
        }

        // "Items sold in <year>": Jan 1 to today (or the whole year for past
        // years), compared with the same span a year earlier.
        $periodEnd = $year === $thisYear ? date('Y-m-d') : "{$year}-12-31";
        $prevEnd = (new \DateTime($periodEnd))->modify('-1 year')->format('Y-m-d');
        $unitsYtd = $this->unitsBetween("{$year}-01-01", $periodEnd, $itemId);
        $unitsPrev = $this->unitsBetween(($year - 1) . '-01-01', $prevEnd, $itemId);

        // Overview chart and the "vs. same period last year" card: only months with recorded sales count.
        // A month the shop recorded no sales in is a gap in the current-year line, not a 0; the card compares
        // those months (leaving out the month still in progress) with the same months of last year.
        $recorded     = $this->monthsWithSales($year);
        $annualChart  = [];
        $compareMonths = [];
        foreach ($monthTotals as $m => $total) {
            $annualChart[] = $m <= $monthsSoFar && isset($recorded[$m]) ? $total : null;
            if ($m <= $monthsSoFar && isset($recorded[$m]) && ! ($year === $thisYear && $m === (int) date('n'))) {
                $compareMonths[] = $m;
            }
        }
        $compareUnits     = array_sum(array_map(fn ($m) => $monthTotals[$m], $compareMonths));
        $comparePrevUnits = array_sum(array_map(fn ($m) => $monthTotalsPrev[$m], $compareMonths));

        $bestMonth = null;
        for ($m = 1; $m <= $monthsSoFar; $m++) {
            if ($monthTotals[$m] > 0 && ($bestMonth === null || $monthTotals[$m] > $bestMonth['units'])) {
                $bestMonth = ['name' => date('F', mktime(0, 0, 0, $m, 1)), 'units' => $monthTotals[$m]];
            }
        }
        $topItem = $this->salesItemModel->topSellers(1, $year)[0] ?? null;

        $weekStart = (new \DateTime($weekAsOf))->modify('-6 days');

        $topSellers = $this->salesItemModel->topSellers(5);
        $maxUnits = $topSellers ? max(array_column($topSellers, 'units_sold')) : 1;

        $data = [
            'title' => 'Sales & Demand Trends',
            'active' => 'trend_analysis',
            'years' => $this->yearsWithSales(),
            'selectedYear' => $year,
            'products' => $products,
            'selectedItem' => $itemId,
            'annualLabels' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            'annualData' => $annualSoFar,
            'annualChart' => $annualChart,
            'compareMonths' => $compareMonths,
            'compareMonthsLabel' => self::monthRuns($compareMonths),
            'compareUnits' => $compareUnits,
            'comparePrevUnits' => $comparePrevUnits,
            'comparePct' => $comparePrevUnits > 0 ? (($compareUnits - $comparePrevUnits) / $comparePrevUnits) * 100 : null,
            'monthsSoFar' => $monthsSoFar,
            'annualDataPrev' => array_values($monthTotalsPrev),
            'annualPeak' => max($monthTotals),
            'weekLabels' => $thisWeek['labels'],
            'weekData' => $thisWeek['data'],
            'weekDataPrev' => $lastWeek['data'],
            'weekAsOf' => $weekAsOf,
            'weekRangeLabel' => self::dateRangeLabel($weekStart, new \DateTime($weekAsOf)),
            'unitsYtd' => $unitsYtd,
            'unitsPrev' => $unitsPrev,
            'changePct' => $unitsPrev > 0 ? (($unitsYtd - $unitsPrev) / $unitsPrev) * 100 : null,
            'periodLabel' => self::dateRangeLabel(new \DateTime("{$year}-01-01"), new \DateTime($periodEnd)),
            'periodEnd' => $periodEnd,
            'prevPeriodLabel' => self::dateRangeLabel(new \DateTime(($year - 1) . '-01-01'), new \DateTime($prevEnd)),
            'bestMonth' => $bestMonth,
            'topItem' => $topItem,
            'topSellers' => $topSellers,
            'maxUnits' => $maxUnits ?: 1,
            'variability' => $variability,
            'variabilityAll' => $variabilityAll,
            'abcClassTotals' => $abcClassTotals,
            'abcTopItems' => $abcTopItems,
            'abcItems' => $abcItems,
            'abcByClass' => $abcByClass,
            'abcClassCounts' => $abcClassCounts,
            'abcUnclassified' => $abcUnclassified,
            'totalStock' => array_sum(array_column(array_filter($products, fn($p) => (int) $p['is_active'] === 1), 'current_stock')),
            'salesToday' => $this->salesTransactionModel->totalForToday(),
        ];

        return $data;
    }

    public function index()
    {
        $data = $this->buildData();
        $tab = (string) $this->request->getGet('tab');
        if ($tab === 'suppliers') { // Suppliers tab (B4)
            $data['supplierTrend'] = \App\Libraries\SupplierTrend::build(\App\Libraries\SupplierTrend::params($this->request->getGet()));
        }
        // Read-only checks that what a tab shows adds up with the receipts / Reports (App\Libraries\ReportReconciliation).
        if ($tab === '' || $tab === 'overview') {
            $data['recon'] = ReportReconciliation::overview((int) $data['unitsYtd'], $data['annualData'], ($data['selectedYear']) . '-01-01', $data['periodEnd'], $data['selectedItem']);
        }
        if ($tab === 'products') {
            $data['recon'] = ReportReconciliation::products($data['topSellers']);
        }
        if ($tab === 'daily') {
            $data['dssRunAt'] = (new DssRunner())->lastRunAt();
        }
        if ($tab === 'abc') {
            $saved = DssValidation::load();
            $data['kmeansValidity'] = ['kmeans' => $saved['kmeans'] ?? null, 'runAt' => $saved['generated_at'] ?? null];
        }
        if ($this->request->getGet('tab') === 'projection') { // Projection tab (B5)
            $data += $this->projectionData($data['products']);
        }

        return view('admin/trend_analysis', $data);
    }

    /**
     * The PDF report: the page's own data (buildData) plus what only the report shows, laid out by
     * TrendReport. Charts are drawn as SVG on the server because Dompdf can't run JavaScript.
     */
    public function pdf()
    {
        $data           = $this->reportData();
        $data['report'] = TrendReport::build($data);

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->loadHtml(view('admin/trend_analysis_pdf', $data));
        $dompdf->render();
        $this->addFooter($dompdf, $data['report']['footer']);

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="sales-demand-trends-' . $data['selectedYear'] . '.pdf"')
            ->setBody($dompdf->output());
    }

    /**
     * Projection tab CSV (B5): one row per active size of the scope with its order suggestion.
     * sales-demand-trends-projection-<all|supplier-id|item-id>-<YYYY-MM-DD>.csv
     */
    public function projectionCsv()
    {
        $scope  = $this->projectionScope($this->pickerProducts(), $this->projectionSupplierOptions());
        $orders = OrderSuggestion::build($scope, RealSales::today());

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="sales-demand-trends-projection-' . $this->scopeSlug($scope) . '-' . $orders['today'] . '.csv"')
            ->setBody(OrderSuggestion::csv($orders));
    }

    /**
     * Projection tab validation CSV: the backtest and Monte Carlo coverage table for the scope (All items also
     * lists every supplier), then the months behind it.
     * sales-demand-trends-validation-<all|supplier-id|item-id>-<YYYY-MM-DD>.csv
     */
    public function validationCsv()
    {
        $options = $this->projectionSupplierOptions();
        $scope   = $this->projectionScope($this->pickerProducts(), $options);
        $scopes  = [$scope];
        if ($scope['type'] === 'all') {
            foreach ($options as $id => $label) {
                $scopes[] = ['type' => (string) $id === DemandProjection::NONE ? 'none' : 'supplier', 'id' => (string) $id, 'label' => $label];
            }
        }
        $shop    = DemandProjection::shop();
        $results = array_map(static fn (array $s) => ProjectionValidation::build($s, [], $shop['real'], $shop), $scopes);

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="sales-demand-trends-validation-' . $this->scopeSlug($scope) . '-' . RealSales::today() . '.csv"')
            ->setBody(ProjectionValidation::csv($results));
    }

    /** The scope as a file-name part. */
    private function scopeSlug(array $scope): string
    {
        return match ($scope['type']) {
            'all'   => 'all',
            'none'  => 'none',
            default => preg_replace('/[^A-Za-z0-9_-]/', '', (string) $scope['id']),
        };
    }

    // ------------------------------------------------------------------ Projection tab (B5)

    /**
     * The Projection tab's data (also the PDF's projection section): the scope (all items, one item, or one
     * supplier), the 12-month projection, the order suggestions, the supplier options and the real-sales note.
     */
    private function projectionData(array $products): array
    {
        $options = $this->projectionSupplierOptions();
        $scope   = $this->projectionScope($products, $options);
        $today   = RealSales::today(); // the app timezone (Asia/Manila)

        $projection = DemandProjection::build($scope, $today);

        return [
            'projection'    => $projection,
            // Backtest + Monte Carlo: reads the projection's months, never changes them.
            'validation'    => ProjectionValidation::build($scope, $projection['months']),
            'orders'        => OrderSuggestion::build($scope, $today),
            'projScope'     => $scope,
            'projSuppliers' => $options,
            'realSalesNote' => RealSales::note(),
        ];
    }

    /**
     * Item OR supplier (the item wins when both are sent); anything unknown is All items. The item must be one the
     * picker offers; the supplier must be one of projectionSupplierOptions().
     *
     * @return array{type: string, id: string|null, label: string}
     */
    private function projectionScope(array $products, array $supplierOptions): array
    {
        $item = $this->request->getGet('item');
        $sup  = $this->request->getGet('supplier');
        if (is_string($item) && $item !== '') {
            foreach ($products as $p) {
                if ((string) $p['item_id'] === $item) {
                    $size = trim((string) ($p['size'] ?? ''));

                    return ['type' => 'item', 'id' => $item, 'label' => $p['item_name'] . ($size !== '' ? " ({$size})" : '')];
                }
            }
        }
        if (is_string($sup) && isset($supplierOptions[$sup])) {
            return ['type' => $sup === DemandProjection::NONE ? 'none' : 'supplier', 'id' => $sup, 'label' => $supplierOptions[$sup]];
        }

        return ['type' => 'all', 'id' => null, 'label' => 'All items'];
    }

    /**
     * Suppliers that are the main supplier of at least one active size (id => label, by name), plus "No main
     * supplier" when an active size has none (or one that no longer exists).
     *
     * @return array<string, string>
     */
    private function projectionSupplierOptions(): array
    {
        $rows = db_connect()->table('products p')
            ->select('p.supplier_id, s.supplier_id AS found, s.company_name, s.is_sample, s.is_active')
            ->join('suppliers s', 's.supplier_id = p.supplier_id', 'left')
            ->where('p.is_active', 1)
            ->groupBy('p.supplier_id, s.supplier_id, s.company_name, s.is_sample, s.is_active')
            ->get()->getResultArray();

        $options = [];
        $none    = false;
        foreach ($rows as $r) {
            if ($r['found'] === null) {
                $none = true;

                continue;
            }
            $options[(string) $r['found']] = SupplierTrend::supplierLabel([
                'name' => (string) ($r['company_name'] ?? $r['found']), 'sample' => (int) $r['is_sample'] === 1, 'archived' => (int) $r['is_active'] === 0,
            ]);
        }
        natcasesort($options);
        if ($none) {
            $options[DemandProjection::NONE] = SupplierTrend::NONE_NAME;
        }

        return $options;
    }

    /** The items the pickers offer: active ones plus any with sales history, so older items stay searchable. */
    private function pickerProducts(): array
    {
        return $this->productModel
            ->where('is_active', 1)
            ->orWhere('item_id IN (SELECT DISTINCT item_id FROM sales_item)', null, false)
            ->orderBy('item_name', 'ASC')->findAll();
    }

    /** buildData() plus the few extras only the report needs (nothing the page shows is recomputed differently). */
    private function reportData(): array
    {
        $data   = $this->buildData();
        $data  += $this->projectionData($data['products']);
        $itemId = $data['selectedItem'];
        $db     = db_connect();

        $itemLabel = null;
        foreach ($data['products'] as $p) {
            if ($itemId && $p['item_id'] === $itemId) {
                $size      = trim((string) ($p['size'] ?? ''));
                $itemLabel = $p['item_name'] . ($size !== '' ? " ({$size})" : '');
            }
        }

        return $data + [
            'itemLabel'   => $itemLabel,
            'generatedAt' => date('M j, Y g:i A'), // the app's timezone is Asia/Manila
            'lastSaleAt'  => $this->salesTransactionModel->lastSaleDate(),
            'dssRunAt'    => $db->table('pdss_computation')->selectMax('computed_at', 'mx')->get()->getRowArray()['mx'] ?? null,
            'weeks12'     => $this->weeksSeries($data['weekAsOf'], $itemId, 12),
        ];
    }

    /**
     * Units sold in each of the last $count 7-day weeks, oldest first. The last week is the same 7
     * days as the page's Weekly view ("this week"), the one before it is the week it compares with.
     *
     * @return list<array{label: string, short: string, units: int}>
     */
    private function weeksSeries(string $endDate, ?string $itemId, int $count): array
    {
        $end   = new \DateTime($endDate);
        $start = (clone $end)->modify('-' . ($count * 7 - 1) . ' days');

        $byDate = [];
        foreach ($this->salesItemModel->dailyQuantities($start->format('Y-m-d'), $end->format('Y-m-d'), $itemId) as $r) {
            $byDate[$r['d']] = (int) $r['qty'];
        }

        $weeks = [];
        for ($w = $count - 1; $w >= 0; $w--) {
            $weekEnd   = (clone $end)->modify('-' . ($w * 7) . ' days');
            $weekStart = (clone $weekEnd)->modify('-6 days');
            $units     = 0;
            for ($d = clone $weekStart; $d <= $weekEnd; $d->modify('+1 day')) {
                $units += $byDate[$d->format('Y-m-d')] ?? 0;
            }
            $weeks[] = [
                'label' => self::dateRangeLabel($weekStart, $weekEnd),
                'short' => $weekStart->format('M j'),
                'units' => $units,
            ];
        }

        return $weeks;
    }

    /** "RfourL Military Supply · Sales & Demand Trends 2026 · Page X of Y" at the foot of every page. */
    private function addFooter(\Dompdf\Dompdf $dompdf, string $footer): void
    {
        $canvas  = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font    = $metrics->getFont('DejaVu Sans', 'normal');
        $size    = 8;
        $width   = $metrics->getTextWidth(str_replace(['{PAGE_NUM}', '{PAGE_COUNT}'], ['99', '99'], $footer), $font, $size);

        $canvas->page_text(($canvas->get_width() - $width) / 2, $canvas->get_height() - 28, $footer, $font, $size, [0.36, 0.38, 0.32]);
    }

    /** Every year that has sales (newest first), always including the current year. */
    private function yearsWithSales(): array
    {
        $rows = db_connect()->table('sales_transaction')->distinct()->select('YEAR(sale_date) AS y')
            ->where(SalesTransactionModel::notVoided(), null, false)->orderBy('y', 'DESC')->get()->getResultArray();
        $years = array_map('intval', array_column($rows, 'y'));
        $years[] = (int) date('Y');
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    /**
     * Total units sold between two dates (inclusive), optionally for one item.
     */
    private function unitsBetween(string $start, string $end, ?string $itemId): int
    {
        return (int) array_sum(array_column($this->salesItemModel->dailyQuantities($start, $end, $itemId), 'qty'));
    }

    /**
     * Readable date range in the app's format: "Sep 24 – 30, 2026",
     * "Sep 28 – Oct 4, 2026" or "Dec 29, 2025 – Jan 4, 2026".
     */
    private static function dateRangeLabel(\DateTime $from, \DateTime $to): string
    {
        if ($from->format('Y') !== $to->format('Y')) {
            return $from->format('M j, Y') . ' – ' . $to->format('M j, Y');
        }
        if ($from->format('m') !== $to->format('m')) {
            return $from->format('M j') . ' – ' . $to->format('M j, Y');
        }
        if ($from->format('j') === $to->format('j')) {
            return $to->format('M j, Y');
        }

        return $from->format('M j') . ' – ' . $to->format('j, Y');
    }

    /**
     * Units sold per month (index 1-12) for one year, optionally scoped to
     * a single item — powers the Annual Demand chart's "This Year" /
     * "Last Year" datasets.
     */
    /** The months (1-12 => true) of a year in which the shop recorded at least one sale, any item. */
    private function monthsWithSales(int $year): array
    {
        $rows = db_connect()->table('sales_transaction')
            ->select('MONTH(sale_date) as m')
            ->where('YEAR(sale_date)', $year)
            ->where(SalesTransactionModel::notVoided(), null, false)
            ->groupBy('m')
            ->get()->getResultArray();

        return array_fill_keys(array_map('intval', array_column($rows, 'm')), true);
    }

    /** [1,2,3,4,5,6,7] => "Jan–Jul"; [1,2,3,5,6] => "Jan–Mar, May–Jun"; [4] => "Apr"; [] => "". */
    public static function monthRuns(array $months): string
    {
        sort($months);
        $name = static fn (int $m): string => date('M', mktime(0, 0, 0, $m, 1, 2000));
        $runs = [];
        foreach ($months as $m) {
            if ($runs && $m === end($runs)[1] + 1) {
                $runs[count($runs) - 1][1] = $m;
            } else {
                $runs[] = [$m, $m];
            }
        }

        return implode(', ', array_map(static fn ($r) => $r[0] === $r[1] ? $name($r[0]) : $name($r[0]) . '–' . $name($r[1]), $runs));
    }

    private function monthlyTotals(int $year, ?string $itemId): array
    {
        $builder = db_connect()->table('sales_item si')
            ->select("MONTH(st.sale_date) as m, SUM(si.quantity_sold) as total")
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->where('YEAR(st.sale_date)', $year)
            ->groupBy('m');

        if ($itemId) {
            $builder->where('si.item_id', $itemId);
        }

        $totals = array_fill(1, 12, 0);
        foreach ($builder->get()->getResultArray() as $row) {
            $totals[(int) $row['m']] = (int) $row['total'];
        }

        return $totals;
    }

    /**
     * 7-day units-sold series ending on $endDate, optionally scoped to one
     * item — powers the Weekly Sales Trend chart's "This Week" / "Last
     * Week" datasets.
     *
     * @return array{labels: string[], data: int[]}
     */
    private function weekSeries(string $endDate, ?string $itemId): array
    {
        $end = new \DateTime($endDate);
        $start = (clone $end)->modify('-6 days');

        $rows = $this->salesItemModel->dailyQuantities($start->format('Y-m-d'), $end->format('Y-m-d'), $itemId);
        $byDate = [];
        foreach ($rows as $r) {
            $byDate[$r['d']] = (int) $r['qty'];
        }

        $labels = [];
        $data = [];
        $cursor = clone $start;
        while ($cursor <= $end) {
            $labels[] = $cursor->format('D');
            $data[] = $byDate[$cursor->format('Y-m-d')] ?? 0;
            $cursor->modify('+1 day');
        }

        return ['labels' => $labels, 'data' => $data];
    }
}
