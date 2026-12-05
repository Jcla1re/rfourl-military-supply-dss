<?php

namespace Tests\Feature;

use App\Libraries\AccountingReports;
use App\Libraries\ProcurementReport;
use App\Libraries\SamplePurchases;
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
 * The SAMPLE purchase history in the database and on Sales & Demand Trends > Suppliers: load / remove touch only
 * the sample tables, it is never in Reports / stock / orders / the scorecard / the Procurement Report / the DSS,
 * real and sample totals stay apart, real purchases still match the Purchases Journal, the gap shading, the
 * labels, the CSV / PDF, and the staleness check (only the sales it was built from count). "Today" is frozen at
 * 2026-12-02 (Time::setTestNow); the official history ends 2026-07-29 and the first real order is 2026-11-08.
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

    private function load(?string $until = null): array
    {
        $r = SamplePurchases::load($until, $this->db, '2026-12-02');
        $this->assertTrue($r['ok'], implode(' ', $r['errors']));

        return $r;
    }

    /** Every sample row, without created_at. */
    private function sampleRows(): array
    {
        $r = $this->db->table('sample_purchase_receipts')->orderBy('receipt_id')->get()->getResultArray();
        foreach ($r as &$row) {
            unset($row['created_at']);
        }

        return [$r, $this->db->table('sample_purchase_lines')->orderBy('line_id')->get()->getResultArray()];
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
            if (! str_starts_with($t, 'sample_purchase_')) {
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
        ];
    }

    // ------------------------------------------------------------------ load / remove

    public function testLoadIsRepeatableMarksEveryRowAndNeverUsesASampleSupplier(): void
    {
        $r = $this->load();
        $this->assertSame('2026-07-29', $r['end']);
        $this->assertGreaterThan(5, $r['receipts']);
        $this->assertSame(['sizes' => 1, 'units' => array_sum(array_column($this->db->table('sales_item')->where('item_id', 'S-1')->get()->getResultArray(), 'quantity_sold')), 'items' => ['S-1']], $r['skipped']['sample_supplier']);
        $this->assertSame(60, $r['by_kind']['bulk']['units'], 'The bulk sale was ordered for the customer.');

        [$receipts, $lines] = $this->sampleRows();
        foreach ($receipts as $x) {
            $this->assertSame([SamplePurchases::VERSION, SamplePurchases::SEED], [(int) $x['generator_version'], (int) $x['seed']]);
            $this->assertContains($x['supplier_id'], ['SUP-001', 'SUP-002'], 'Never a sample supplier.');
            $this->assertLessThanOrEqual('2026-07-29', $x['arrival_date'], 'Nothing after the end date.');
        }
        foreach ($lines as $x) {
            $this->assertSame([SamplePurchases::VERSION, SamplePurchases::SEED], [(int) $x['generator_version'], (int) $x['seed']]);
        }

        $this->load();
        $this->assertSame([$receipts, $lines], $this->sampleRows(), 'Loading again gives identical rows.');
    }

    public function testLoadIsRefusedWithoutAnEndDateAndUntilCanOnlyBeEarlier(): void
    {
        $this->stSetting('sales_history_end', null);
        $r = SamplePurchases::load(null, $this->db, '2026-12-02');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('--until', $r['errors'][0]);
        $this->assertSame(0, $this->db->table('sample_purchase_receipts')->countAllResults(), 'Nothing written.');

        $this->assertSame('2026-06-30', $this->load('2026-06-30')['end'], 'With the setting empty, --until is the end.');

        $this->stSetting('sales_history_end', '2026-07-29');
        $this->assertFalse(SamplePurchases::load('2026-08-15', $this->db, '2026-12-02')['ok'], 'Not after Official history ends.');
    }

    public function testTheCommandIsRefusedOnProductionWithoutTheLiveFlag(): void
    {
        SamplePurchases::$environmentForTests = 'production';
        foreach (['load', 'remove'] as $action) {
            $out = $this->runCommand($action);
            $this->assertStringContainsString('Refused: CI_ENVIRONMENT is production', $out);
        }
        $this->assertSame(0, $this->db->table('sample_purchase_receipts')->countAllResults());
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
        $this->assertSame(0, $this->db->table('sample_purchase_receipts')->countAllResults());
        $this->assertSame(0, $this->db->table('sample_purchase_lines')->countAllResults());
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
        // Every file that names the sample tables or the library: nothing in stock, orders, documents, the
        // scorecard, Reports, the Procurement Report, notifications, the projection / validation or the DSS.
        $allowed = [
            'app/Libraries/SamplePurchases.php', 'app/Commands/SamplePurchases.php', 'app/Libraries/SupplierTrend.php',
            'app/Database/Migrations/2026-12-06-100000_CreateSamplePurchases.php',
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
                if (preg_match('/sample_purchase|SamplePurchases/i', $src) === 1) {
                    $found[] = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1 + strlen('backend-ci4/'));
                }
            }
        }
        sort($found);
        sort($allowed);
        $this->assertSame($allowed, $found);
    }

    // ------------------------------------------------------------------ the tab

    public function testRealAndSampleAreKeptApartAndRealStillMatchesThePurchasesJournal(): void
    {
        $plain = $this->build('y');
        $this->load();
        foreach (['y', 'm', 'w'] as $g) {
            $d = $this->build($g);
            $journal = AccountingReports::purchasesJournal($d['window']['from'], $d['window']['to'])['total']['amount'];
            $this->assertSame((int) round($journal * 100), $d['total']['cents_in'], "{$g}: real purchases = the Purchases Journal");
            $this->assertTrue($d['journal_match']);
            $this->assertSame($d['journal_cents'], $d['total']['cents_in']);
        }

        $d = $this->build('y');
        $this->assertTrue($d['sample']['on']);
        $this->assertSame($plain['total']['cents_in'], $d['total']['cents_in'], 'The real total is the same with or without the sample.');
        $this->assertSame(231000, $d['total']['cents_in']);
        $sample = (int) round((float) $this->db->query('SELECT SUM(quantity * unit_price) AS s FROM sample_purchase_lines')->getRow()->s * 100);
        $this->assertSame($sample, $d['total']['cents_sp'], 'The sample total is the sample rows, on its own.');
        foreach ($d['table'] as $r) {
            $this->assertSame($r['key'] === 'SUP-001' ? 231000 : 0, $r['cents_in'], $r['key'] . ': real purchases only');
        }
        $this->assertSame(array_sum(array_column($d['table'], 'cents_sp')), $d['total']['cents_sp']);
    }

    public function testOnlyTheGapBetweenTheSampleAndTheFirstOrderIsShaded(): void
    {
        $this->assertSame(array_merge(array_fill(0, 10, true), [false, false]), $this->build('m')['shaded'], 'No sample: everything before November.');
        $this->load();
        $d = $this->build('m'); // Jan - Dec 2026
        $this->assertSame([false, false, false, false, false, false, false, true, true, true, false, false], $d['shaded'], 'Aug, Sep and Oct only (July has sample, November the first order).');
        $this->assertSame([7, 9], [$d['shade_from'], $d['shade_until']]);
        $this->assertSame('No purchase records between Jul 29, 2026 and Nov 8, 2026', $d['shade_text']);
        $this->assertNotContains(true, $this->build('y')['shaded'], 'Yearly: no whole year is in the gap.');
        $this->assertGreaterThan(0, array_sum(array_map(static fn ($s) => array_sum(array_filter($s['values'])), $this->build('y')['buy_sp_series'])));
    }

    public function testTheTabLabelsTheSample(): void
    {
        $this->assertStringNotContainsString(SamplePurchases::LEGEND, $this->page('&group=y'), 'Nothing about a sample before it is loaded.');
        $this->load();
        $html = $this->page('&group=y');
        $this->assertStringContainsString(SamplePurchases::LEGEND, $html);
        $this->assertStringContainsString('Sample data reconstructed from actual sales: an opening stock per item, then orders of 20 when stock fell to 2, plus special orders for bulk sales, with supplier delivery times. Real purchase records start Nov 8, 2026.', $html);
        $this->assertStringContainsString('Real purchases match the Purchases Journal: ₱2,310.00 (sample excluded).', $html);
        $this->assertMatchesRegularExpression('/₱2,310\.00 <small>real<\/small>/', $html);
        $this->assertMatchesRegularExpression('/id="tsCardSample">&middot; ₱[\d,]+\.\d\d sample/', $html);
        $this->assertStringContainsString('Purchases received (₱)<small>sample</small>', $html);
        $this->assertStringContainsString('"buySp":[{', $html);

        $one = $this->page('&group=y&supplier=SUP-002');
        $this->assertStringContainsString('id="tsSingleTotals"', $one);
        $this->assertStringContainsString('₱0.00 real', $one);
        $this->assertStringContainsString(SamplePurchases::LEGEND, $one);
    }

    public function testTheCsvAndPdfShowTheSampleApart(): void
    {
        $this->load();
        $csv = (string) $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=y')->response()->getBody();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $head = array_flip($rows[0]);
        $sum  = 0.0;
        foreach (array_slice($rows, 1) as $r) {
            $sum += (float) $r[$head['sample_purchases_received']];
            if ($r[$head['supplier']] === 'Quiapo Patches Co') {
                $this->assertSame('0.00', $r[$head['purchases_received']], 'Real column: real only.');
            }
        }
        $this->assertSame($this->build('y')['total']['cents_sp'], (int) round($sum * 100));

        $d    = $this->build('y');
        $html = view('admin/trend_suppliers_pdf', ['d' => $d, 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']);
        $this->assertStringContainsString('Real purchase records start Nov 8, 2026.', $html);
        $this->assertStringContainsString(SamplePurchases::LEGEND, $html);
        $this->assertStringContainsString('Real purchases match the Purchases Journal', $html);
        $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=y')->assertStatus(200);

        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(['2025'], [['name' => 'X', 'color' => '#4B6A3F', 'values' => [10.0], 'hatch' => true]]);
        $this->assertStringContainsString('<line', $svg, 'Sample bars are hatched in the PDF.');
    }

    public function testThePurchasesChartSubtitleSaysWhatIsRealAndWhatIsSample(): void
    {
        $this->assertStringContainsString(SupplierTrend::PURCHASES_CAPTION, $this->page('&group=y'), 'No sample: the caption as before.');
        $this->load();
        $caption = 'Real: delivered orders, by the date received, at the price paid. Sample (hatched): reconstructed purchase history, prepared by the researchers.';
        $this->assertSame($caption, SupplierTrend::PURCHASES_CAPTION_SAMPLE);
        $this->assertStringContainsString('id="tsBuyCaption">' . esc($caption), $this->page('&group=y'));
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
        $received = static fn (?string $sid): int => (int) db_connect()->query('SELECT SUM(l.quantity) AS q FROM sample_purchase_lines l JOIN sample_purchase_receipts r ON r.receipt_id = l.receipt_id' . ($sid !== null ? " WHERE r.supplier_id = '{$sid}'" : ''))->getRow()->q;
        $all = ['received' => $received(null), 'sold' => $sold(['A-1', 'A-2', 'B-1']), 'left' => $received(null) - $sold(['A-1', 'A-2', 'B-1']), 'today' => 15];
        $this->assertGreaterThan(0, $all['sold']);
        $this->assertGreaterThan(0, $all['left'], 'The sample never sells stock it did not buy.');

        foreach (['y', 'm', 'w'] as $g) {
            $this->assertSame($all, $this->build($g)['sample']['stock'], "{$g}: the whole sample period, whatever the window");
        }
        $this->assertSame($all, SupplierTrend::build(['group' => 'm', 'end' => '2024-06-30', 'supplier' => 'all'])['sample']['stock'], 'An earlier window: the same.');

        $text = 'Sample units received ' . number_format($all['received']) . ' − units sold ' . number_format($all['sold']) . ' = ' . number_format($all['left'])
            . ' pieces left in stock (actual stock today: 15). Purchases include the stock still on hand.';
        $this->assertSame($text, SamplePurchases::stockText($all));
        $this->assertStringContainsString('id="tsSampleStock">' . esc($text), $this->page('&group=w'));
        $this->assertStringContainsString(esc($text), view('admin/trend_suppliers_pdf', ['d' => $this->build('w'), 'charts' => ['sales' => '', 'buy' => ''], 'generatedAt' => 'now']));

        // One supplier: its own numbers.
        $b = ['received' => $received('SUP-002'), 'sold' => $sold(['B-1']), 'left' => $received('SUP-002') - $sold(['B-1']), 'today' => 5];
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

        // Weekly: the 12 weeks to Dec 2 are all after the sample's end date.
        $d = $this->build('w');
        $this->assertSame(0, $d['total']['orders_sp']);
        $this->assertSame([], $d['buy_sp_series']);
        $w = $this->page('&group=w');
        $this->assertStringNotContainsString('id="tsCardSample"', $w, 'No "· ₱0.00 sample".');
        $this->assertStringNotContainsString('class="ts-sp-legend"', $w, 'No legend entry without data.');
        $this->assertStringContainsString('₱2,310.00 <small>real</small>', $w);

        $one = $this->page('&group=w&supplier=SUP-001');
        $this->assertStringNotContainsString('class="ts-sp-legend"', $one);
        $this->assertMatchesRegularExpression('/id="tsSingleTotals">Purchases received in this window: ₱2,310\.00 real<\/p>/', $one);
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
        $this->load();
        // SUP-002, weekly: no sales and no purchases in the 12 weeks to Dec 2.
        $one = $this->page('&group=w&supplier=SUP-002');
        $this->assertStringContainsString('"empty":true', $one);
        $this->assertStringContainsString('"emptyText":"No sales or purchases in this window"', $one);
        $this->assertStringContainsString('"minAxis":' . SupplierTrend::MIN_AXIS, $one);
        $this->assertStringContainsString('suggestedMax: TS.minAxis', $one);
        $this->assertStringContainsString('Math.max(TS.minAxis,', $one, 'The light bars are scaled to a normal axis, not to ₱1.');
        $this->assertStringContainsString('"empty":false', $this->page('&group=w&supplier=SUP-001'), 'SUP-001 sold and received in November.');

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
