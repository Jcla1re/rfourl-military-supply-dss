<?php

use App\Libraries\ReportReconciliation as R;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\SupplierTrendFixture;

/**
 * Do the Sales & Demand Trends totals add up with Reports? The checks pass on consistent data, say so in the page,
 * and fail loudly (both numbers) when a total does not match.
 *
 * @internal
 */
final class ReportReconciliationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SupplierTrendFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierTrend('2026-12-02 10:00:00');
        $this->stItem('A-1', 'SUP-001', 'Shirt');
        $this->stItem('B-1', 'SUP-002', 'Patch');
        $this->stItem('N-1', null, 'Loose');
        $this->stSale('2026-11-03', [['A-1', 2, 500.00], ['B-1', 1, 300.00], ['N-1', 1, 50.00]], 50.00);
        $this->stSale('2026-06-10', [['A-1', 1, 500.00]]);
        $this->stSale('2025-11-20', [['B-1', 2, 300.00]]);
        $this->stOrder('SO-1', 'SUP-001', 'Delivered', '2026-11-08', null, '2026-11-11', [['A-1', 10, 10, 231.00]]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('renderer');
        $this->tearDownSupplierTrend();
        parent::tearDown();
    }

    private function xpath(string $url): \DOMXPath
    {
        $result = $this->asOwner()->get($url);
        $result->assertStatus(200);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $result->response()->getBody());

        return new \DOMXPath($doc);
    }

    private static function text(\DOMXPath $x, string $query): string
    {
        $node = $x->query($query)->item(0);

        return $node === null ? '' : trim(preg_replace('/\s+/', ' ', $node->textContent));
    }

    public function testADisagreementIsReportedWithBothNumbers(): void
    {
        $items = R::items('Items sold', 10, 12);
        $this->assertFalse($items['ok']);
        $this->assertSame('Totals check failed: Items sold shows 10 items, the Sales Journal receipts have 12.', $items['text']);
        $this->assertTrue(R::items('Items sold', 12, 12)['ok']);
    }

    public function testItemsAreCountedFromTheSaleLinesOfRealReceipts(): void
    {
        $this->assertSame(5, R::units('2026-01-01', '2026-12-31'), '2 + 1 + 1 in November, 1 in June.');
        $this->assertSame(3, R::units('2026-01-01', '2026-12-31', 'A-1'));
        $this->assertSame(2, R::units('2025-01-01', '2025-12-31'));
        $this->assertSame(1, R::units('2026-11-03', '2026-11-03', 'N-1'), 'The last day counts.');

        $this->stSale('2026-07-01', [['A-1', 40, 500.00]], 0.0, null, true); // voided
        $this->assertSame(5, R::units('2026-01-01', '2026-12-31'), 'A voided receipt is not counted.');
        $this->assertSame([3, 3, 1], [R::itemUnitsAllTime('A-1'), R::itemUnitsAllTime('B-1'), R::itemUnitsAllTime('N-1')]);
    }

    public function testTheOverviewCheckPassesAndFailsOnADifferentChart(): void
    {
        $ok = R::overview(5, [0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 4, 0], '2026-01-01', '2026-12-02', null);
        $this->assertTrue($ok['ok']);
        $this->assertSame('Totals check passed: 5 items, the same as the sale lines of the Sales Journal receipts.', $ok['text']);

        $bad = R::overview(5, [0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 3, 0], '2026-01-01', '2026-12-02', null);
        $this->assertFalse($bad['ok']);
        $this->assertSame('Totals check failed: Items sold shows 5 items, the monthly chart adds up to 4.', $bad['text']);

        $this->assertFalse(R::overview(6, [6], '2026-01-01', '2026-12-02', null)['ok'], 'The shown total must equal the receipts (5).');
    }

    public function testTheProductsCheckComparesEachTopSellerWithTheReceipts(): void
    {
        $this->assertTrue(R::products([['item_id' => 'A-1', 'units_sold' => 3], ['item_id' => 'B-1', 'units_sold' => 3]])['ok']);

        $bad = R::products([['item_id' => 'A-1', 'units_sold' => 4]]);
        $this->assertFalse($bad['ok']);
        $this->assertSame('Totals check failed: A-1 shows 4, receipts have 3.', $bad['text']);
    }

    public function testThePagesShowTheirLines(): void
    {
        $overview = $this->xpath('admin/trend-analysis?year=2026');
        $this->assertSame('Totals check passed: 5 items, the same as the sale lines of the Sales Journal receipts.', self::text($overview, '//*[@id="reconOverview"]'));

        $products = $this->xpath('admin/trend-analysis?tab=products');
        $this->assertStringStartsWith('Totals check passed', self::text($products, '//*[@id="reconProducts"]'));
    }

    public function testTheDailyDemandTabSaysWhichDssRunItShows(): void
    {
        $this->db->table('pdss_computation')->insert(['item_id' => 'A-1', 'computed_at' => '2026-11-01 10:00:00', 'eoq_value' => 12, 'safety_stock' => 1, 'reorder_point' => 3, 'lead_time_days' => 5]);
        $daily = $this->xpath('admin/trend-analysis?tab=daily');

        $this->assertSame('From the DSS run on Nov 1, 2026. Items ranked by daily sales.', self::text($daily, '//*[@id="dssRunDate"]'));
    }

    public function testTheAbcTabShowsTheClusterScoresFromTheLastValidation(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dssk-' . bin2hex(random_bytes(4));
        mkdir($dir);
        \App\Libraries\DssValidation::useDirectory($dir);

        try {
            $none = $this->xpath('admin/trend-analysis?tab=abc');
            $this->assertStringContainsString('No cluster scores yet', self::text($none, '//*[@id="kmeansNone"]'));

            $scores = [];
            foreach ([[2, .944, .4, 1635, 1.0, 1.0], [3, .845, .469, 2231, 1.0, 1.0], [4, .841, .465, 2748, .986, .97], [5, .718, .536, 3114, .95, .86], [6, .667, .564, 3467, .846, .73]] as [$k, $s, $d, $c, $a, $m]) {
                $scores[] = ['k' => $k, 'silhouette' => $s, 'davies_bouldin' => $d, 'calinski_harabasz' => $c, 'ari_mean' => $a, 'ari_min' => $m, 'sizes' => [800, 60, 30]];
            }
            \App\Libraries\DssValidation::save(['status' => 'ok', 'generated_at' => '2026-12-01 09:00:00', 'kmeans' => ['scores' => $scores, 'n_items' => 890, 'zero_demand_items' => 359, 'distinct_points' => 110, 'stability_seeds' => 10]]);
            $x = $this->xpath('admin/trend-analysis?tab=abc');

            $this->assertSame(5, $x->query('//table[@id="kmeansTable"]/tbody/tr')->length, 'K = 2 to 6.');
            $this->assertStringContainsString('used by the DSS', self::text($x, '//table[@id="kmeansTable"]/tbody/tr[2]'));
            $reason = self::text($x, '//*[@id="kmeansReason"]');
            $this->assertStringContainsString('three ABC classes', $reason);
            $this->assertStringContainsString('silhouette 0.845', $reason);
            $this->assertStringContainsString('does not score best on every measure', $reason);
        } finally {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
            \App\Libraries\DssValidation::useDirectory(null);
        }
    }

    public function testTheProcurementReportTotalSaysOrdersPlacedAndDoesNotClaimAMatch(): void
    {
        $x = $this->xpath('admin/procurement-report?tab=suppliers&period=monthly&date=2026-11-15');
        $total = self::text($x, '//table[@id="spGrandTotal"]');

        $this->assertStringStartsWith('Orders placed in this period', $total);
        $this->assertStringNotContainsString('Matches Reports', (string) $x->document->textContent);
    }
}
