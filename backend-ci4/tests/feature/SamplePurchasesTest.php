<?php

namespace Tests\Feature;

use App\Libraries\AccountingReports;
use App\Libraries\ProcurementReport;
use App\Libraries\SamplePurchases;
use App\Libraries\SampleSales;
use App\Libraries\StockCard;
use App\Libraries\SupplierScorecard;
use App\Libraries\SupplierTrend;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;
use Tests\Support\SupplierTrendFixture;

/**
 * The SAMPLE sales and SAMPLE purchase history in the database and on Sales & Demand Trends > Suppliers: one load /
 * remove for both, touching only the sample tables; never in Reports / stock / orders / the scorecard / the
 * Procurement Report / the DSS; real and sample totals stay apart; the team's TEST data after "Official history
 * ends" is hidden on the tab (never deleted) and real purchases still match the Purchases Journal for the official
 * dates; the gap shading, the labels, the CSV / PDF, the stock line, the Top supplier card and the staleness check
 * (only the sales it was built from count). "Today" is frozen at 2026-12-02 (Time::setTestNow); the official history
 * ends 2026-07-29; a test sale on Nov 3 and test orders on Nov 8 / Nov 11 come after it (real use has not started).
 *
 * @internal
 */
final class SamplePurchasesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StreamFilterTrait;
    use SupplierTrendFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierTrend('2026-12-02 10:00:00');
        $this->stSampleTables();
        $this->stSetting('sales_history_end', '2026-07-29');
        $this->stSupplier('SMP-001', 'Sample Co (made up)', true);
        $this->stItem('A-1', 'SUP-001', 'Shirt');
        $this->stItem('A-2', 'SUP-001', 'Cap');
        $this->stItem('B-1', 'SUP-002', 'Patch');
        $this->stItem('S-1', 'SMP-001', 'Odd');
        // About three years of official sales, a bulk sale, a voided one, and test sales after the end date.
        $d = strtotime('2024-01-08 UTC');
        $n = 0;
        while ($d <= strtotime('2026-07-27 UTC')) {
            $date = gmdate('Y-m-d', $d);
            $this->stSale($date, [['A-1', 1 + $n % 3, 500.00], ['B-1', 1, 300.00]]);
            if ($n % 5 === 0) {
                $this->stSale($date, [['A-2', 1, 250.00], ['S-1', 1, 90.00]]);
            }
            $d += 86400 * 9;
            $n++;
        }
        $this->stSale('2025-03-04', [['B-1', 60, 280.00]], 0, null, false, true);
        $this->stSale('2025-04-04', [['A-1', 2, 500.00]], 0, null, true);
        $this->stSale('2026-11-03', [['A-1', 2, 500.00]]);
        // Real orders: a cancelled one starts the records (Nov 8), one Delivered.
        $this->stOrder('SO-1', 'SUP-001', 'Cancelled', '2026-11-08', null, null, [['A-1', 5, null, 231.00]]);
        $this->stOrder('SO-2', 'SUP-001', 'Delivered', '2026-11-09', null, '2026-11-11', [['A-1', 10, 10, 231.00]]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('renderer');
        SamplePurchases::$environmentForTests = null;
        $this->tearDownSupplierTrend();
        parent::tearDown();
    }

    private function load(?string $sampleTo = null): array
    {
        $r = SamplePurchases::load($sampleTo, $this->db, '2026-12-02');
        $this->assertTrue($r['ok'], implode(' ', $r['errors']));

        return $r;
    }

    /** Every sample row (purchases, then sales), without created_at. */
    private function sampleRows(): array
    {
        $out = [];
        foreach (['sample_purchase_receipts' => 'receipt_id', 'sample_purchase_lines' => 'line_id', 'sample_sales' => 'sale_id', 'sample_sale_lines' => 'line_id'] as $t => $key) {
            $rows = $this->db->table($t)->orderBy($key)->get()->getResultArray();
            foreach ($rows as &$row) {
                unset($row['created_at']);
            }
            unset($row);
            $out[] = $rows;
        }

        return $out;
    }

    private function build(string $g = 'm', string $supplier = 'all'): array
    {
        return SupplierTrend::build(['group' => $g, 'end' => '', 'supplier' => $supplier]);
    }

    private function page(string $query): string
    {
        $result = $this->asOwner()->get('admin/trend-analysis?tab=suppliers' . $query);
        $result->assertStatus(200);

        return (string) $result->response()->getBody();
    }

    /** Everything the sample must never change: Reports, stock, orders, scorecard, Procurement Report, every other table. */
    private function snapshot(): array
    {
        $tables = [];
        foreach ($this->db->listTables() as $t) {
            if (! str_starts_with($t, 'sample_')) {
                $tables[$t] = $this->db->table($t)->get()->getResultArray();
            }
        }
        $dss = $this->db->table('dss_parameters')->get()->getRowArray();

        return [
            'tables'      => $tables,
            'purchases'   => AccountingReports::purchasesJournal('2021-01-01', '2026-12-31', 'month'),
            'sales'       => AccountingReports::salesJournal('2021-01-01', '2026-12-31', 'month'),
            'summary'     => AccountingReports::summary('2021-01-01', '2026-12-31', 'year'),
            'profit'      => AccountingReports::grossProfit('2021-01-01', '2026-12-31', 'year'),
            'stock_card'  => StockCard::build('A-1', '2021-01-01', '2026-12-31'),
            'scorecard'   => SupplierScorecard::forSuppliers(null, $this->db, '2026-12-02'),
            'procurement' => ProcurementReport::rows(ProcurementReport::filters([]), $dss),
            'reports_csv' => (string) $this->asOwner()->get('admin/reports/csv?type=purchases&from=2021-01-01&to=2026-12-31')->response()->getBody(),
            'sales_csv'   => (string) $this->asOwner()->get('admin/reports/csv?type=sales&from=2021-01-01&to=2026-12-31')->response()->getBody(),
            'recon_units' => \App\Libraries\ReportReconciliation::units('2021-01-01', '2026-12-31'),
            'real_sales'  => \App\Libraries\RealSales::apply($this->db->table('sales_transaction')->select('COUNT(*) AS n, SUM(total_amount) AS t', false))->get()->getRowArray(),
        ];
    }

    // ------------------------------------------------------------------ load / remove

    public function testLoadIsRepeatableMarksEveryRowAndNeverUsesASampleSupplier(): void
    {
        $r = $this->load();
        $this->assertSame(['2026-07-29', '2026-11-30'], [$r['end'], $r['to']], 'The setting, and the fixed sample end date.');
        $this->assertGreaterThan(5, $r['receipts']);
        $this->assertSame(['sizes' => 1, 'units' => array_sum(array_column($this->db->table('sales_item')->where('item_id', 'S-1')->get()->getResultArray(), 'quantity_sold')), 'items' => ['S-1']], $r['skipped']['sample_supplier']);
        $this->assertSame(60, $r['by_kind']['bulk']['units'], 'The bulk sale was ordered for the customer.');
        $this->assertGreaterThan(0, $r['sales']['receipts']);

        [$receipts, $lines, $sales, $saleLines] = $this->sampleRows();
        foreach ($receipts as $x) {
            $this->assertSame([SamplePurchases::VERSION, SamplePurchases::SEED], [(int) $x['generator_version'], (int) $x['seed']]);
            $this->assertContains($x['supplier_id'], ['SUP-001', 'SUP-002'], 'Never a sample supplier.');
            $this->assertLessThanOrEqual('2026-11-30', $x['arrival_date'], 'Nothing after the sample end date.');
            $this->assertSame(['2026-07-29', '2026-11-30'], [$x['source_end'], $x['sample_to']]);
        }
        foreach ($lines as $x) {
            $this->assertSame([SamplePurchases::VERSION, SamplePurchases::SEED], [(int) $x['generator_version'], (int) $x['seed']]);
        }
        $this->assertNotEmpty($sales);
        foreach ($sales as $x) {
            $this->assertSame([SampleSales::VERSION, SampleSales::SEED], [(int) $x['generator_version'], (int) $x['seed']]);
            $this->assertStringStartsWith('SS-', $x['receipt_no']);
            $this->assertGreaterThan('2026-07-29 23:59:59', $x['sale_date']);
            $this->assertLessThanOrEqual('2026-11-30 12:00:00', $x['sale_date']);
            $this->assertSame(['2026-07-29', '2026-11-30', $receipts[0]['source_fingerprint']], [$x['source_end'], $x['sample_to'], $x['source_fingerprint']]);
        }
        foreach ($saleLines as $x) {
            $this->assertContains($x['supplier_id'], ['SUP-001', 'SUP-002'], 'Never a sample supplier.');
            $this->assertNotSame('S-1', $x['item_id'], "S-1's main supplier is a sample one: no sample sales.");
        }

        $this->load();
        $this->assertSame([$receipts, $lines, $sales, $saleLines], $this->sampleRows(), 'Loading again gives identical rows.');
    }

    public function testTheHistoryUpToTheOfficialEndIsExactlyVersionOne(): void
    {
        $this->load();
        // Version 1 = the same generator without sample sales, ending on the official end.
        $sales = [];
        foreach ($this->db->query("SELECT st.sale_date, si.item_id, si.quantity_sold, si.is_bulk FROM sales_item si JOIN sales_transaction st ON st.sales_id = si.sales_id WHERE st.voided_at IS NULL AND st.sale_date < '2026-07-30 00:00:00' ORDER BY st.sale_date, st.sales_id, si.sales_item_id")->getResultArray() as $x) {
            $sales[] = ['date' => substr($x['sale_date'], 0, 10), 'item_id' => $x['item_id'], 'qty' => (int) $x['quantity_sold'], 'bulk' => (int) $x['is_bulk'] === 1];
        }
        $products = [];
        foreach ($this->db->table('products')->get()->getResultArray() as $x) {
            $products[$x['item_id']] = ['supplier_id' => $x['supplier_id'], 'supplier_min_qty' => null, 'unit_cost' => (float) $x['unit_cost']];
        }
        $suppliers = [];
        foreach ($this->db->table('suppliers')->get()->getResultArray() as $x) {
            $suppliers[$x['supplier_id']] = ['lead_time_days' => (int) $x['lead_time_days'], 'is_sample' => (int) $x['is_sample'] === 1];
        }
        $v1 = SamplePurchases::plan($sales, $products, $suppliers, 20, '2026-07-29');

        $db = [];
        foreach ($this->db->table('sample_purchase_receipts')->where('arrival_date <=', '2026-07-29')->orderBy('receipt_id')->get()->getResultArray() as $x) {
            $lines = $this->db->table('sample_purchase_lines')->where('receipt_id', $x['receipt_id'])->orderBy('line_id')->get()->getResultArray();
            $db[] = ['receipt_no' => $x['receipt_no'], 'supplier_id' => $x['supplier_id'], 'order_date' => $x['order_date'], 'arrival_date' => $x['arrival_date'], 'is_late' => (int) $x['is_late'], 'payment_method' => $x['payment_method'],
                'lines' => array_map(static fn ($l) => ['item_id' => $l['item_id'], 'kind' => $l['kind'], 'quantity' => (int) $l['quantity'], 'unit_price' => number_format((float) $l['unit_price'], 2, '.', '')], $lines)];
        }
        $this->assertNotEmpty($db);
        $this->assertSame($v1['receipts'], $db, 'Same receipts, lines, units and pesos up to Jul 29, 2026 as version 1.');
        $this->assertSame(0, $this->db->table('sample_purchase_receipts')->where('order_date <=', '2026-07-29')->where('arrival_date >', '2026-07-29')->countAllResults(), 'Nothing decided on or before Jul 29 arrives later.');
    }

    public function testLoadIsRefusedWithoutTheSettingAndTheSampleEndDateIsChecked(): void
    {
        $this->stSetting('sales_history_end', null);
        $r = SamplePurchases::load(null, $this->db, '2026-12-02');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString("'Official history ends'", $r['errors'][0]);
        $this->stSetting('sales_history_end', '2026-07-29');
        foreach (['2026-07-29' => 'must be after', '2026-12-05' => 'future'] as $to => $why) {
            $this->assertStringContainsString($why, SamplePurchases::load($to, $this->db, '2026-12-02')['errors'][0], $to);
        }
        $this->stSetting('real_use_start', '2026-11-15');
        $this->assertStringContainsString("'Real use starts'", SamplePurchases::load(null, $this->db, '2026-12-02')['errors'][0], 'Nov 30 would overlap real use.');
        foreach (['sample_purchase_receipts', 'sample_sales'] as $t) {
            $this->assertSame(0, $this->db->table($t)->countAllResults(), "Nothing written ({$t}).");
        }
        $this->assertSame('2026-10-31', $this->load('2026-10-31')['to'], '--sample-to before Real use starts: fine.');
        $this->assertLessThanOrEqual('2026-10-31 23:59:59', (string) $this->db->query('SELECT MAX(sale_date) AS d FROM sample_sales')->getRow()->d, 'No sample sale after --sample-to.');
        $this->assertStringContainsString('--until is no longer used', $this->runCommand('load --until 2026-06-30'));
    }

    public function testTheCommandIsRefusedOnProductionWithoutTheLiveFlag(): void
    {
        SamplePurchases::$environmentForTests = 'production';
        foreach (['load', 'remove'] as $action) {
            $out = $this->runCommand($action);
            $this->assertStringContainsString('Refused: CI_ENVIRONMENT is production', $out);
        }
        $this->assertSame(0, $this->db->table('sample_purchase_receipts')->countAllResults());
        $this->assertSame(0, $this->db->table('sample_sales')->countAllResults());
    }

    public function testOneCommandLoadsAndRemovesSalesAndPurchasesTogether(): void
    {
        $out = $this->runCommand('load');
        $this->assertStringContainsString('Sample sales loaded for Jul 30–Nov 30, 2026', $out);
        $this->assertStringContainsString('Sample purchase history loaded', $out);
        $this->assertGreaterThan(0, $this->db->table('sample_sales')->countAllResults());
        $this->assertGreaterThan(0, $this->db->table('sample_purchase_receipts')->countAllResults());
        $this->assertTrue(SamplePurchases::status($this->db)['fresh']);

        $this->assertStringContainsString('Removed', $this->runCommand('remove'));
        foreach (['sample_sales', 'sample_sale_lines', 'sample_purchase_receipts', 'sample_purchase_lines'] as $t) {
            $this->assertSame(0, $this->db->table($t)->countAllResults(), $t);
        }
    }

    public function testSampleSalesAndPurchasesOutOfStepAreHidden(): void
    {
        $this->load();
        $this->db->table('sample_sale_lines')->emptyTable();
        $this->db->table('sample_sales')->emptyTable();
        $status = SamplePurchases::status($this->db);
        $this->assertTrue($status['loaded']);
        $this->assertFalse($status['fresh'], 'Purchases without their sample sales: not shown.');
        $d = $this->build('y');
        $this->assertSame([0, 0], [$d['total']['cents_sp'], $d['total']['cents_ss']]);
        $this->assertTrue($d['sample']['stale']);
    }

    private function runCommand(string $action): string
    {
        $this->resetStreamFilterBuffer();
        command('sample-purchases ' . $action);

        return $this->getStreamFilterBuffer();
    }

    public function testRemoveDeletesOnlySampleRows(): void
    {
        $before = $this->snapshot()['tables'];
        $this->load();
        $r = SamplePurchases::remove($this->db);
        $this->assertTrue($r['ok']);
        $this->assertGreaterThan(0, $r['receipts']);
        $this->assertGreaterThan(0, $r['sales']);
        foreach (['sample_purchase_receipts', 'sample_purchase_lines', 'sample_sales', 'sample_sale_lines'] as $t) {
            $this->assertSame(0, $this->db->table($t)->countAllResults(), $t);
        }
        $this->assertSame($before, $this->snapshot()['tables'], 'Every other table is exactly as before.');
    }

    // ------------------------------------------------------------------ never anywhere else

    public function testLoadingChangesNothingOutsideTheSuppliersTab(): void
    {
        $before = $this->snapshot();
        $this->load();
        $after = $this->snapshot();
        foreach ($before as $what => $value) {
            $this->assertSame($value, $after[$what], "{$what} is unchanged after loading the sample.");
        }
        $this->assertNotSame('', $before['reports_csv']);
    }

    public function testOnlyTheSuppliersTabReadsTheSampleTables(): void
    {
        // Every file that names the sample tables or the libraries (sample purchases AND sample sales): nothing in
        // stock, orders, documents, the scorecard, Reports, the Journals, the Procurement Report, notifications, the
        // projection / validation, ReportReconciliation or the DSS.
        $allowed = [
            'app/Libraries/SamplePurchases.php', 'app/Commands/SamplePurchases.php', 'app/Libraries/SupplierTrend.php', 'app/Libraries/SampleSales.php',
            'app/Database/Migrations/2026-12-06-100000_CreateSamplePurchases.php', 'app/Database/Migrations/2026-12-08-100000_CreateSampleSales.php',
        ];
        $root  = str_replace('\\', '/', realpath(ROOTPATH . '..'));
        $found = [];
        foreach (['backend-ci4/app', 'backend-ci4/public', 'ml-service'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (! preg_match('/\.(php|py|js)$/', $f->getFilename()) || str_contains($f->getPathname(), 'node_modules') || str_contains($f->getPathname(), '.venv')) {
                    continue;
                }
                $src = (string) file_get_contents($f->getPathname());
                if (preg_match('/sample_purchase|SamplePurchases|sample_sale|SampleSales/i', $src) === 1) {
                    $found[] = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1 + strlen('backend-ci4/'));
                }
            }
        }
        sort($found);
        sort($allowed);
        $this->assertSame($allowed, $found);
    }

    // ------------------------------------------------------------------ the tab

    public function testTestDataAfterTheOfficialEndIsHiddenOnTheTabButNeverDeleted(): void
    {
        $count = static fn (): array => [db_connect()->table('sales_transaction')->countAllResults(), db_connect()->table('stock_order')->countAllResults()];
        $before = $count();
        foreach (['y', 'm', 'w'] as $g) {
            $d = $this->build($g);
            $this->assertSame(0, $d['total']['cents_in'], "{$g}: the Nov 11 test order is not a real purchase.");
            $this->assertNull($d['orders_start'], "{$g}: no real orders (Nov 8 / Nov 9 are test orders).");
            $this->assertSame('No orders recorded yet', $d['no_orders']);
            $this->assertTrue($d['journal_match'], "{$g}: real purchases = the Purchases Journal for the official dates");
        }
        // The Nov 3 test sale: not in 2026's sales here.
        $y    = $this->build('y');
        $sold = (int) round((float) $this->db->query("SELECT SUM(total_amount) AS t FROM sales_transaction WHERE voided_at IS NULL AND sale_date >= '2026-01-01' AND sale_date < '2026-07-30'")->getRow()->t * 100);
        $this->assertSame($sold, array_sum(array_map(static fn ($r) => $r['per']['2026-01-01'] ?? 0, $y['table'])), '2026: official sales only.');
        $csv = (string) $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=m')->response()->getBody();
        $this->assertStringNotContainsString('2026-11-01,2026-11-30,"Tactical Gear Inc",no,no,2,', $csv);
        // Still there for Reports, the Journal and stock: hidden here, never deleted.
        $this->assertSame($before, $count());
        $this->assertSame(231000, (int) round(AccountingReports::purchasesJournal('2026-11-01', '2026-11-30')['total']['amount'] * 100), 'The Journal still lists the test order.');

        // Real use starts Nov 1: the November sale and order count again.
        $this->stSetting('real_use_start', '2026-11-01');
        $d = $this->build('y');
        $this->assertSame(231000, $d['total']['cents_in']);
        $this->assertSame('2026-11-08', $d['orders_start']);
        $this->assertTrue($d['journal_match']);
        $this->assertSame('Real purchases match the Purchases Journal for official dates (to Jul 29, 2026, and from Nov 1, 2026): ₱2,310.00. Orders in between are test orders and are not shown here.', $d['journal_text']);
    }

    public function testRealAndSampleAreKeptApartAndRealStillMatchesThePurchasesJournal(): void
    {
        $plain = $this->build('y');
        $this->load();
        foreach (['y', 'm', 'w'] as $g) {
            $d = $this->build($g);
            $journal = 0;
            foreach (SupplierTrend::realRanges($d['window']['from'], $d['window']['to'], $d['real']) as [$from, $to]) {
                $journal += (int) round(AccountingReports::purchasesJournal($from, $to)['total']['amount'] * 100);
            }
            $this->assertSame($journal, $d['total']['cents_in'], "{$g}: real purchases = the Purchases Journal for the official dates");
            $this->assertTrue($d['journal_match']);
            $this->assertSame($d['journal_cents'], $d['total']['cents_in']);
        }

        $d = $this->build('y');
        $this->assertTrue($d['sample']['on']);
        $this->assertSame($plain['total']['cents_in'], $d['total']['cents_in'], 'The real total is the same with or without the sample.');
        $this->assertSame($plain['total']['cents'], $d['total']['cents'], 'The real sales too.');
        $this->assertSame(0, $d['total']['cents_in']);
        $sample = (int) round((float) $this->db->query('SELECT SUM(quantity * unit_price) AS s FROM sample_purchase_lines')->getRow()->s * 100);
        $this->assertSame($sample, $d['total']['cents_sp'], 'The sample purchases are the sample rows, on their own.');
        $sales = (int) round((float) $this->db->query('SELECT SUM(quantity * selling_price) AS s FROM sample_sale_lines')->getRow()->s * 100);
        $this->assertGreaterThan(0, $sales);
        $this->assertSame($sales, $d['total']['cents_ss'], 'The sample sales are the sample rows, on their own.');
        $this->assertSame($sales, (int) round((float) $this->db->query('SELECT SUM(total_amount) AS s FROM sample_sales')->getRow()->s * 100), 'Receipt totals = their lines.');
        foreach ($d['table'] as $r) {
            $this->assertSame(0, $r['cents_in'], $r['key'] . ': real purchases only');
        }
        $this->assertSame(array_sum(array_column($d['table'], 'cents_sp')), $d['total']['cents_sp']);
        $this->assertSame(array_sum(array_column($d['table'], 'cents_ss')), $d['total']['cents_ss']);
        $this->assertSame($plain['total']['change'], $d['total']['change'], 'The % change is real sales only.');
    }

    public function testTheGapAfterTheLastDataIsShadedOnBothCharts(): void
    {
        // No sample: the sales after Jul 29 are no data (Aug - Dec); no real orders yet: every purchases period shaded.
        $d = $this->build('m'); // Jan - Dec 2026
        $this->assertSame(array_merge(array_fill(0, 7, false), array_fill(0, 5, true)), $d['sales_shaded']);
        $this->assertSame([[7, 11]], $d['sales_shade_runs']);
        $this->assertSame('No data after Jul 29, 2026 — real use not started', $d['sales_shade_text']);
        $this->assertSame(array_fill(0, 12, true), $d['shaded']);
        $this->assertSame('No orders recorded yet', $d['shade_text']);
        $this->assertNull($d['sales_series'][0]['values'][8], 'A gap month is no data, not ₱0.');

        $this->load();
        $d = $this->build('m');
        $this->assertSame(array_merge(array_fill(0, 11, false), [true]), $d['sales_shaded'], 'Only December: the sample covers Jul 30 - Nov 30.');
        $this->assertSame($d['sales_shaded'], $d['shaded']);
        $this->assertSame([[11, 11]], $d['shade_runs']);
        $this->assertSame('No data after Nov 30, 2026 — real use not started', $d['shade_text']);
        $this->assertNotContains(true, $this->build('y')['shaded'], 'Yearly: no whole year is in the gap.');
        $this->assertGreaterThan(0, array_sum(array_map(static fn ($s) => array_sum(array_filter($s['values'])), $this->build('y')['buy_sp_series'])));
        $this->assertGreaterThan(0, array_sum(array_map(static fn ($s) => array_sum(array_filter($s['values'])), $this->build('y')['sales_ss_series'])));

        // Real use starts Dec 1: no gap left.
        $this->stSetting('real_use_start', '2026-12-01');
        $this->assertNotContains(true, $this->build('m')['shaded']);
        $this->assertNotContains(true, $this->build('m')['sales_shaded']);
    }

    public function testTheShadedAreaHasAShortLabelAndTheFullSentenceIsUnderTheChart(): void
    {
        $this->load();
        $d = $this->build('m');
        $this->assertSame(SupplierTrend::GAP_LABEL, $d['sales_shade_label']);
        $this->assertSame(SupplierTrend::GAP_LABEL, $d['shade_label']);
        $html = $this->page('&group=m');
        $this->assertStringContainsString('"salesShadeText":"No data yet"', $html, 'The chart gets the short label.');
        $this->assertStringContainsString('"shadeText":"No data yet"', $html);
        $this->assertStringNotContainsString('"shadeText":"No data after', $html);
        $this->assertStringContainsString('id="tsSalesShadeNote">Shaded: No data after Nov 30, 2026 — real use not started.</p>', $html);
        $this->assertStringContainsString('id="tsBuyShadeNote">Shaded: No data after Nov 30, 2026 — real use not started.</p>', $html);
        $this->assertStringContainsString('measureText(opts.text).width <= right - left - 8', $html, 'Hidden when it does not fit.');

        // The PDF: the one-month gap (Dec) is too narrow for the label; the sentence is under both charts.
        $pdf = view('admin/trend_suppliers_pdf', ['d' => $d, 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        $this->assertSame(2, substr_count($pdf, 'Shaded: No data after Nov 30, 2026 — real use not started.'));
        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(array_fill(0, 12, 'M'), [], ['shadeRuns' => [[11, 11]], 'shadeText' => SupplierTrend::GAP_LABEL]);
        $this->assertStringNotContainsString('No data yet', $svg, 'One narrow column: no label.');
        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(array_fill(0, 12, 'M'), [], ['shadeRuns' => [[7, 11]], 'shadeText' => SupplierTrend::GAP_LABEL]);
        $this->assertStringContainsString('No data yet', $svg, 'Five columns: the label fits.');
    }

    public function testTheRankedTableSaysWhichColumnsAreRealAndWhichSample(): void
    {
        $this->assertStringNotContainsString('id="tsTableGroups"', $this->page('&group=y'), 'No sample: no groups.');
        $this->load();
        $html = $this->page('&group=y');
        $this->assertMatchesRegularExpression('/id="tsTableGroups">\s*<th><\/th>\s*<th colspan="8" class="ts-group-real">Real \(official sales to Jul 29, 2026\)<\/th>\s*<th colspan="5" class="sp ts-group-sp">Sample \(prepared by the researchers\)<\/th>/', $html);
        // One group row says it: no "real" / "sample" sub-label under each column header.
        $table = substr($html, strpos($html, 'id="tsTable"'), strpos($html, '</thead>', strpos($html, 'id="tsTable"')) - strpos($html, 'id="tsTable"'));
        $this->assertStringNotContainsString('<small>real</small>', $table);
        $this->assertStringNotContainsString('<small>sample</small>', $table);
        foreach (['Units sold', 'Sales (₱)', 'Share', 'Units received', 'Purchases received (₱)', 'Orders received'] as $h) {
            $this->assertStringContainsString('<th class="num">' . $h . '</th>', $table, $h);
        }
        $this->assertStringContainsString('<th class="num sp">Units sold</th>', $table);
        $this->assertStringContainsString('<th class="num sp">Receipts</th>', $table);

        $pdf = view('admin/trend_suppliers_pdf', ['d' => $this->build('y'), 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        // The group row is inside the thead, which Dompdf repeats on every page (display: table-header-group).
        $this->assertMatchesRegularExpression('/<thead>(?:(?!<\/thead>).)*<th colspan="8" class="group">Real \(official sales to Jul 29, 2026\)<\/th><th colspan="5" class="group sp">Sample \(prepared by the researchers\)<\/th>/s', $pdf);
        $this->assertStringContainsString('thead { display: table-header-group; }', $pdf);
        $this->assertStringContainsString('<th class="num">Units sold</th><th class="num">Sales (₱)</th><th class="num">Share</th>', $pdf);
        $this->assertStringNotContainsString('(real)</th>', $pdf);
        $this->assertStringNotContainsString('(sample)</th>', $pdf);

        // Real use started: just "Real".
        $this->stSetting('real_use_start', '2026-12-01');
        $this->assertSame('Real', $this->build('y')['real_group']);
        $this->assertStringContainsString('<th colspan="8" class="ts-group-real">Real</th>', $this->page('&group=y'));
    }

    public function testTheSalesChangeComparesOnlyDaysWithRealDataInBothPeriods(): void
    {
        $this->load();
        $sum = static function (string $from, string $to): int {
            $c = 0;
            foreach (SupplierTrend::saleLines($from, $to, ['end' => '2026-07-29', 'start' => null]) as $l) {
                $c += $l['cents'];
            }

            return $c;
        };
        foreach (['y', 'm'] as $g) {
            $d = $this->build($g);
            $this->assertTrue($d['compare']['real_only'], $g);
            $this->assertSame([['2026-01-01', '2026-07-29']], $d['compare']['cur_ranges'], $g);
            $this->assertSame([['2025-01-01', '2025-07-29']], $d['compare']['prev_ranges'], $g);
            $this->assertSame('vs Jan 1 – Jul 29, 2025 (real data only)', $d['compare']['text'], $g);
            $this->assertSame('Jan 1 – Jul 29, 2026', $d['compare']['cur_label'], $g);
            $this->assertSame(SupplierTrend::change($sum('2026-01-01', '2026-07-29'), $sum('2025-01-01', '2025-07-29')), $d['total']['change'], $g . ': Jan 1 – Jul 29 both years, real sales only.');
            $this->assertSame('Jan 1 – Jul 29, 2025 (real data only)', $d['vs_sub'], $g);
            $this->assertNotSame('none', $d['total']['change']['kind'], $g);
        }
        $this->assertSame('vs 2025', $this->build('y')['vs_header'], 'The header says what it compares.');
        $this->assertSame('vs 2025', $this->build('m')['vs_header']);

        // Weekly: the 12 weeks to Dec 2 are all after the official end: "—", never a %, and no row has one either.
        $w = $this->build('w');
        $this->assertTrue($w['compare']['none']);
        $this->assertSame(['kind' => 'none', 'pct' => null], $w['total']['change']);
        foreach ($w['table'] as $r) {
            $this->assertSame('none', $r['change']['kind'], $r['key']);
        }
        $this->assertSame('no real data in both', $w['vs_sub']);
        $this->assertSame('vs prev. period', $w['vs_header']);

        $html = $this->page('&group=y');
        $this->assertMatchesRegularExpression('/id="tsCardSalesChange">Jan 1 – Jul 29, 2026: <span[^>]*>[^<]+<\/span> vs Jan 1 – Jul 29, 2025 \(real data only\)<\/div>/', $html);
        // The page, like the PDF: the header is just "vs 2025"; the dates are the PDF's line, once under the table.
        $this->assertStringContainsString('id="tsVsHeader">vs 2025</th>', $html);
        $this->assertStringContainsString('<p class="ts-note" id="tsVsNote">vs 2025: Jan 1 – Jul 29, 2025, real data only.</p>', $html);
        $weekly = $this->page('&group=w');
        $this->assertStringContainsString('id="tsCardSalesChange"><span>&mdash;</span> no days with real data in both periods to compare</div>', $weekly);
        $this->assertStringContainsString('id="tsVsHeader">vs prev. period</th>', $weekly);
        $this->assertStringContainsString('<p class="ts-note" id="tsVsNote">vs prev. period: no days with real data in both periods.</p>', $weekly);
        $pdf = view('admin/trend_suppliers_pdf', ['d' => $this->build('y'), 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        $this->assertStringContainsString('<td>Jan 1 – Jul 29, 2026 vs Jan 1 – Jul 29, 2025 (real data only)</td>', $pdf);
        // The PDF: the header is just "vs 2025"; the dates are one short line under the table.
        $this->assertStringContainsString('<th class="num">vs 2025</th>', $pdf);
        $this->assertStringContainsString('<p class="note" id="vsNote">vs 2025: Jan 1 – Jul 29, 2025, real data only.</p>', $pdf);
        $this->assertStringContainsString('vs prev. period: no days with real data in both periods.', view('admin/trend_suppliers_pdf', ['d' => $this->build('w'), 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']));

        // Real use starts Dec 1: the comparison covers Jan 1 – Jul 29 and Dec 1 – Dec 2 (both real), not the gap.
        $this->stSetting('real_use_start', '2026-12-01');
        $d = $this->build('y');
        $this->assertSame([['2026-01-01', '2026-07-29'], ['2026-12-01', '2026-12-02']], $d['compare']['cur_ranges']);
        $this->assertSame([['2025-01-01', '2025-07-29'], ['2025-12-01', '2025-12-02']], $d['compare']['prev_ranges']);
        $this->assertSame('vs Jan 1 – Jul 29, 2025 and Dec 1 – 2, 2025 (real data only)', $d['compare']['text']);

        // No history end: the whole periods, as before.
        $this->stSetting('sales_history_end', null);
        $this->stSetting('real_use_start', null);
        $d = $this->build('y');
        $this->assertFalse($d['compare']['real_only']);
        $this->assertSame('vs Jan 1 – Dec 2, 2025 (same days)', $d['compare']['text']);
        $this->assertSame('vs 2025', $d['vs_header']);
        $this->assertSame('Jan 1 – Dec 2, 2025 (same days)', $d['vs_sub']);
    }

    /**
     * The whole ranked table fits the A4 page (14 columns with a sample shown), with long supplier names: rendered by
     * Dompdf, no cell, table or chart goes past the right margin. Monthly, Weekly, Yearly and the one-supplier PDF.
     */
    public function testThePdfRankedTableFitsThePage(): void
    {
        $this->load();
        $this->db->table('suppliers')->where('supplier_id', 'SUP-001')->update(['company_name' => 'Manila Field Uniforms and Tactical Gear Trading Corporation']);
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['company_name' => 'Quiapo Embroidery & Patches Company Incorporated']);
        foreach ([['m', 'all'], ['w', 'all'], ['y', 'all'], ['m', 'SUP-001'], ['y', 'SUP-002']] as [$g, $s]) {
            $d      = $this->build($g, $s);
            $this->assertTrue($d['sample']['on']);
            $labels = array_column($d['periods'], 'short');
            $blank  = \App\Libraries\PdfCharts::dataUri(\App\Libraries\SupplierTrendPdfCharts::stackedColumns($labels, []));
            $pdf    = new \Dompdf\Dompdf((new \Dompdf\Options())->set('defaultFont', 'DejaVu Sans'));
            $pdf->setPaper('a4', 'portrait');
            $pdf->loadHtml(view('admin/trend_suppliers_pdf', ['d' => $d, 'charts' => ['sales' => $blank, 'buy' => $blank, 'single' => $blank], 'generatedAt' => 'now']));
            $right = 0.0;
            $cells = 0;
            $pdf->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame) use (&$right, &$cells): void {
                if (in_array($frame->get_node()->nodeName, ['td', 'th', 'table', 'img'], true)) {
                    [$x, , $w] = $frame->get_border_box();
                    $right = max($right, $x + $w);
                    $cells++;
                }
            }]]);
            $pdf->render();
            $edge = $pdf->getCanvas()->get_width() - 36 * 0.75; // the 36px right page margin
            $this->assertGreaterThan(30, $cells, "{$g}/{$s}: the table was measured");
            $this->assertLessThanOrEqual($edge + 0.5, $right, "{$g}/{$s}: nothing past the right margin (table border 0.3pt)");
        }
    }

    public function testTheTabLabelsTheSample(): void
    {
        $this->assertStringNotContainsString(SamplePurchases::LEGEND, $this->page('&group=y'), 'Nothing about a sample before it is loaded.');
        $this->load();
        $html = $this->page('&group=y');
        $this->assertStringContainsString(SamplePurchases::LEGEND, $html);
        $this->assertStringContainsString(SamplePurchases::SALES_LEGEND, $html);
        $this->assertStringContainsString('Sample data, prepared by the researchers. Official sales end Jul 29, 2026; sample sales and purchases continue it to Nov 30, 2026. Real use has not started.', $html);
        $this->assertStringNotContainsString('Real purchase records start', $html);
        $this->assertStringContainsString('Real purchases match the Purchases Journal for official dates (to Jul 29, 2026): ₱0.00. Orders after that are test orders and are not shown here (sample excluded).', $html);
        $this->assertMatchesRegularExpression('/₱0\.00 <small>real<\/small>/', $html);
        $this->assertMatchesRegularExpression('/id="tsCardSample">&middot; ₱[\d,]+\.\d\d sample/', $html);
        $this->assertMatchesRegularExpression('/id="tsCardSampleSold">&middot; ₱[\d,]+\.\d\d sample/', $html);
        $this->assertStringContainsString('No real orders recorded yet.', $html);
        $this->assertStringContainsString('<th colspan="5" class="sp ts-group-sp">Sample (prepared by the researchers)</th>', $html);
        $this->assertStringContainsString('<th class="num sp">Purchases received (₱)</th>', $html);
        $this->assertStringContainsString('<th class="num sp">Sales (₱)</th>', $html);
        $this->assertStringContainsString('"buySp":[{', $html);
        $this->assertStringContainsString('"salesSs":[{', $html);

        $one = $this->page('&group=y&supplier=SUP-002');
        $this->assertStringContainsString('id="tsSingleTotals"', $one);
        $this->assertStringContainsString('₱0.00 real', $one);
        $this->assertStringContainsString(SamplePurchases::LEGEND, $one);
    }

    public function testTheTopSupplierIsRealAndFallsBackToSampleSalesLabelledSample(): void
    {
        $this->load();
        $y = $this->build('y');
        $this->assertFalse($y['top']['from_sample'], 'A window with real sales: the top REAL seller.');
        $this->assertStringNotContainsString('% of sample sales', $this->page('&group=y'));

        // 12 weeks to Nov 30: only sample sales (the official history ended Jul 29, the Nov 3 sale is a test sale).
        $w = SupplierTrend::build(['group' => 'w', 'end' => '2026-11-30', 'supplier' => 'all']);
        $this->assertSame(0, $w['total']['cents']);
        $this->assertNotNull($w['top']);
        $this->assertTrue($w['top']['from_sample']);
        $best = $w['table'];
        usort($best, static fn ($a, $b) => $b['cents_ss'] <=> $a['cents_ss']);
        $this->assertSame($best[0]['key'], $w['top']['key'], 'The highest sample sales.');
        $html = $this->page('&group=w&end=2026-11-30');
        $this->assertStringContainsString('id="tsTopName">' . esc($w['top']['name']) . ' (Sample)', $html);
        $this->assertStringContainsString('% of sample sales (no real sales in this window)', $html);
        $pdf = view('admin/trend_suppliers_pdf', ['d' => $w, 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        $this->assertStringContainsString(esc($w['top']['name']) . ' (Sample)', $pdf);

    }

    public function testTheCsvAndPdfShowTheSampleApart(): void
    {
        $this->load();
        $csv = (string) $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=y')->response()->getBody();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $head = array_flip($rows[0]);
        $sp = 0.0;
        $ss = 0.0;
        foreach (array_slice($rows, 1) as $r) {
            $sp += (float) $r[$head['sample_purchases_received']];
            $ss += (float) $r[$head['sample_sales']];
            $this->assertSame('0.00', $r[$head['purchases_received']], 'Real column: real only (the test order is not real).');
        }
        $this->assertSame($this->build('y')['total']['cents_sp'], (int) round($sp * 100));
        $this->assertSame($this->build('y')['total']['cents_ss'], (int) round($ss * 100));

        // Monthly: December is in the gap: no data, empty cells (not 0).
        $m = array_map('str_getcsv', array_filter(explode("\n", trim(substr((string) $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=m')->response()->getBody(), 3)))));
        $dec = array_values(array_filter($m, static fn ($l) => $l[0] === '2026-12-01'));
        $this->assertNotEmpty($dec);
        foreach ($dec as $l) {
            $this->assertSame(['', ''], [$l[5], $l[6]], 'Gap: no sales figure.');
            $this->assertSame(['', ''], array_slice($l, 13), 'Gap: no sample sales figure.');
        }

        $d    = $this->build('y');
        $html = view('admin/trend_suppliers_pdf', ['d' => $d, 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        $this->assertStringContainsString('Official sales end Jul 29, 2026; sample sales and purchases continue it to Nov 30, 2026. Real use has not started.', $html);
        $this->assertStringContainsString(SamplePurchases::LEGEND, $html);
        $this->assertStringContainsString('Real purchases match the Purchases Journal for official dates (to Jul 29, 2026)', $html);
        $this->assertStringContainsString('class="group sp">Sample (prepared by the researchers)</th>', $html);
        $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=y')->assertStatus(200);
        $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=m&supplier=SUP-001')->assertStatus(200);

        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(['2025'], [['name' => 'X', 'color' => '#4B6A3F', 'values' => [10.0], 'hatch' => true]]);
        $this->assertStringContainsString('<line', $svg, 'Sample bars are hatched in the PDF.');
        $svg = \App\Libraries\SupplierTrendPdfCharts::pairedColumns(['a', 'b'], [100.0, null], [50.0, null], '#111111', '#222222', '#E4E1D8', ['salesSp' => [30.0, 0.0], 'sampleOn' => true, 'salesSampleLabel' => SamplePurchases::SALES_LEGEND]);
        $this->assertStringContainsString(SamplePurchases::SALES_LEGEND, $svg, 'One supplier: hatched sample sales with their legend entry.');
        $this->assertStringContainsString('Sales (real)', $svg);
        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(['a', 'b', 'c'], [], ['shadeRuns' => [[0, 0], [2, 2]], 'shadeText' => 'No data here']);
        $this->assertSame(2, substr_count($svg, 'No data here'), 'Each shaded run is drawn.');
    }

    public function testThePurchasesChartSubtitleSaysWhatIsRealAndWhatIsSample(): void
    {
        $this->assertStringContainsString(SupplierTrend::PURCHASES_CAPTION, $this->page('&group=y'), 'No sample: the caption as before.');
        $this->assertStringContainsString('id="tsSalesCaption">' . esc(SupplierTrend::SALES_CAPTION) . '<', $this->page('&group=y'));
        $this->load();
        $caption = 'Real: delivered orders, by the date received, at the price paid. Sample (hatched): reconstructed purchase history, prepared by the researchers.';
        $this->assertSame($caption, SupplierTrend::PURCHASES_CAPTION_SAMPLE);
        $this->assertStringContainsString('id="tsBuyCaption">' . esc($caption), $this->page('&group=y'));
        $this->assertStringContainsString('id="tsSalesCaption">' . esc(SupplierTrend::SALES_CAPTION . ' ' . SupplierTrend::SALES_CAPTION_SAMPLE), $this->page('&group=y'));
        $this->assertStringContainsString(esc($caption), $this->page('&group=y&supplier=SUP-001'));
        foreach (['all', 'SUP-001'] as $s) {
            $html = view('admin/trend_suppliers_pdf', ['d' => $this->build('y', $s), 'charts' => ['sales' => '', 'buy' => '', 'single' => ''], 'generatedAt' => 'now']);
            $this->assertStringContainsString(esc($caption), $html, "PDF, {$s}");
        }
    }

    public function testTheStockLineAlwaysCoversTheWholeSamplePeriod(): void
    {
        $this->assertNull($this->build('y')['sample']['stock'], 'Not loaded: no stock line.');
        $this->assertStringNotContainsString('tsSampleStock', $this->page('&group=y'));
        $this->load();

        // Official sales only (not voided, on or before the end date), of the items the sample covers (S-1's supplier is a sample one).
        $sold = static fn (array $items): int => (int) db_connect()->query("SELECT SUM(si.quantity_sold) AS q FROM sales_item si JOIN sales_transaction st ON st.sales_id = si.sales_id WHERE st.voided_at IS NULL AND st.sale_date < '2026-07-30 00:00:00' AND si.item_id IN ('" . implode("','", $items) . "')")->getRow()->q;
        $sampleSold = static fn (array $items): int => (int) db_connect()->query("SELECT SUM(quantity) AS q FROM sample_sale_lines WHERE item_id IN ('" . implode("','", $items) . "')")->getRow()->q;
        $received = static fn (?string $sid): int => (int) db_connect()->query('SELECT SUM(l.quantity) AS q FROM sample_purchase_lines l JOIN sample_purchase_receipts r ON r.receipt_id = l.receipt_id' . ($sid !== null ? " WHERE r.supplier_id = '{$sid}'" : ''))->getRow()->q;
        $items = ['A-1', 'A-2', 'B-1'];
        $all = ['received' => $received(null), 'sold' => $sold($items), 'sample_sold' => $sampleSold($items), 'left' => $received(null) - $sold($items) - $sampleSold($items), 'today' => 15, 'end' => '2026-07-29', 'to' => '2026-11-30'];
        $this->assertGreaterThan(0, $all['sold']);
        $this->assertGreaterThan(0, $all['sample_sold']);
        $this->assertGreaterThanOrEqual(0, $all['left'], 'The sample never sells stock it did not buy.');

        foreach (['y', 'm', 'w'] as $g) {
            $this->assertSame($all, $this->build($g)['sample']['stock'], "{$g}: the whole sample period, whatever the window");
        }
        $this->assertSame($all, SupplierTrend::build(['group' => 'm', 'end' => '2024-06-30', 'supplier' => 'all'])['sample']['stock'], 'An earlier window: the same.');

        $text = 'Sample units received ' . number_format($all['received']) . ' − units sold ' . number_format($all['sold']) . ' (official to Jul 29, 2026) − sample units sold '
            . number_format($all['sample_sold']) . ' (Jul 30–Nov 30, 2026) = ' . number_format($all['left']) . ' pieces left on Nov 30, 2026 (actual stock today: 15).';
        $this->assertSame($text, SamplePurchases::stockText($all));
        $this->assertStringContainsString('id="tsSampleStock">' . esc($text), $this->page('&group=w'));
        $this->assertStringContainsString(esc($text), view('admin/trend_suppliers_pdf', ['d' => $this->build('w'), 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']));

        // One supplier: its own numbers.
        $b = ['received' => $received('SUP-002'), 'sold' => $sold(['B-1']), 'sample_sold' => $sampleSold(['B-1']), 'left' => $received('SUP-002') - $sold(['B-1']) - $sampleSold(['B-1']), 'today' => 5, 'end' => '2026-07-29', 'to' => '2026-11-30'];
        $this->assertSame($b, $this->build('w', 'SUP-002')['sample']['stock']);
        $this->assertStringContainsString(esc(SamplePurchases::stockText($b)), $this->page('&group=y&supplier=SUP-002'));
        $this->assertStringContainsString(esc(SamplePurchases::stockText($b)), view('admin/trend_suppliers_pdf', ['d' => $this->build('y', 'SUP-002'), 'charts' => ['single' => ''], 'generatedAt' => 'now']));
        $this->assertNull($this->build('y', 'SMP-001')['sample']['stock'], 'A supplier with no sample purchases: no line.');

        $this->stSale('2026-05-05', [['A-1', 1, 500.00]]);
        $this->assertNull($this->build('y')['sample']['stock'], 'Out of date: no line.');
    }

    public function testAWindowWithoutSamplePurchasesShowsNoSampleTotalOrLegend(): void
    {
        $this->load();
        $y = $this->page('&group=y');
        $this->assertStringContainsString('id="tsCardSample"', $y);
        $this->assertStringContainsString('class="ts-sp-legend"', $y);

        // A sample ending Aug 31: the 12 weeks to Dec 2 (from Sep 14) are all after it.
        $this->load('2026-08-31');
        $d = $this->build('w');
        $this->assertSame(0, $d['total']['orders_sp']);
        $this->assertSame([], $d['buy_sp_series']);
        $this->assertSame([], $d['sales_ss_series']);
        $w = $this->page('&group=w');
        $this->assertStringNotContainsString('id="tsCardSample"', $w, 'No "· ₱0.00 sample".');
        $this->assertStringNotContainsString('id="tsCardSampleSold"', $w);
        $this->assertStringNotContainsString('class="ts-sp-legend"', $w, 'No legend entry without data.');
        $this->assertStringContainsString('₱0.00 <small>real</small>', $w);

        $one = $this->page('&group=w&supplier=SUP-001');
        $this->assertStringNotContainsString('class="ts-sp-legend"', $one);
        $this->assertMatchesRegularExpression('/id="tsSingleTotals">Purchases received in this window: ₱0\.00 real<\/p>/', $one);
        $this->assertStringContainsString('"purchasesSp":null,"spOn":true', $one);
        $this->assertStringContainsString('Purchases received (real)', $one);

        foreach (['all', 'SUP-001'] as $s) {
            $html = view('admin/trend_suppliers_pdf', ['d' => $this->build('w', $s), 'charts' => ['sales' => '', 'buy' => '', 'single' => ''], 'generatedAt' => 'now']);
            $this->assertStringNotContainsString(' sample <span class="badge">', $html, "PDF {$s}: no sample total");
            $this->assertStringNotContainsString('(hatched bars)', $html, "PDF {$s}");
            $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=w&supplier=' . $s)->assertStatus(200);
        }
        $svg = \App\Libraries\SupplierTrendPdfCharts::pairedColumns(['a', 'b'], [100.0, 0.0], [50.0, 0.0], '#111111', '#222222', '#E4E1D8', ['purchasesSp' => [0.0, 0.0], 'sampleOn' => true, 'sampleLabel' => SamplePurchases::LEGEND]);
        $this->assertStringNotContainsString(SamplePurchases::LEGEND, $svg, 'PDF: no sample legend entry without sample data.');
        $this->assertStringContainsString('Purchases received (real)', $svg);
        $svg = \App\Libraries\SupplierTrendPdfCharts::pairedColumns(['a'], [100.0], [50.0], '#111111', '#222222', '#E4E1D8', ['purchasesSp' => [20.0], 'sampleOn' => true, 'sampleLabel' => SamplePurchases::LEGEND]);
        $this->assertStringContainsString(SamplePurchases::LEGEND, $svg);
    }

    public function testAnEmptyWindowHasANormalAxisAndSaysSo(): void
    {
        $this->load('2026-08-31');
        // SUP-002, weekly: no sales and no purchases in the 12 weeks to Dec 2 (the sample ends Aug 31, the rest is test data).
        $one = $this->page('&group=w&supplier=SUP-002');
        $this->assertStringContainsString('"empty":true', $one);
        $this->assertStringContainsString('"emptyText":"No sales or purchases in this window"', $one);
        $this->assertStringContainsString('"minAxis":' . SupplierTrend::MIN_AXIS, $one);
        $this->assertStringContainsString('suggestedMax: TS.minAxis', $one);
        $this->assertStringContainsString('Math.max(TS.minAxis,', $one, 'The light bars are scaled to a normal axis, not to ₱1.');
        $this->assertStringContainsString('"empty":false', $this->page('&group=y&supplier=SUP-001'), 'SUP-001 sold over the years.');

        $labels = array_fill(0, 12, 'x');
        $svg = \App\Libraries\SupplierTrendPdfCharts::pairedColumns($labels, array_fill(0, 12, 0.0), array_merge(array_fill(0, 7, null), array_fill(0, 5, 0.0)), '#111111', '#222222', '#E4E1D8', ['emptyText' => 'No sales or purchases in this window']);
        $this->assertStringContainsString('>₱1k<', $svg, 'PDF: a ₱1k axis, not ₱1.');
        $this->assertStringNotContainsString('>₱1<', $svg);
        $this->assertStringContainsString('No sales or purchases in this window', $svg);
        $svg = \App\Libraries\SupplierTrendPdfCharts::pairedColumns(['a'], [100.0], [0.0], '#111111', '#222222', '#E4E1D8', ['emptyText' => 'No sales or purchases in this window']);
        $this->assertStringNotContainsString('No sales or purchases', $svg, 'Only when the window is empty.');
        $this->assertStringContainsString('>₱1k<', \App\Libraries\SupplierTrendPdfCharts::stackedColumns(['a'], []));
        $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=w&supplier=SUP-002')->assertStatus(200);
    }

    public function testNewSalesAfterTheEndDateKeepTheSampleButChangedOfficialSalesHideIt(): void
    {
        $this->load();
        $this->stSale('2026-11-20', [['A-1', 3, 500.00]]);
        $this->stSale('2026-07-30', [['B-1', 1, 300.00]]);
        $this->assertTrue(SamplePurchases::status($this->db)['fresh'], 'Sales after the end date never make the sample out of date.');
        $this->assertTrue($this->build('y')['sample']['on']);

        $this->stSale('2026-05-05', [['A-1', 1, 500.00]]);
        $status = SamplePurchases::status($this->db);
        $this->assertTrue($status['loaded']);
        $this->assertFalse($status['fresh'], 'A new official sale: out of date.');
        $d = $this->build('y');
        $this->assertFalse($d['sample']['on']);
        $this->assertTrue($d['sample']['stale']);
        $this->assertSame(0, $d['total']['cents_sp'], 'Hidden, not shown half right.');
        $this->assertStringContainsString('id="tsSampleStale"', $this->page('&group=y'));

        $this->load();
        $this->assertTrue(SamplePurchases::status($this->db)['fresh'], 'Loading again brings it back.');
        $this->db->table('sales_transaction')->where('sale_date <', '2024-02-01')->update(['voided_at' => '2026-12-01 10:00:00']);
        $this->assertFalse(SamplePurchases::status($this->db)['fresh'], 'Voiding an official sale: out of date.');
    }
}
