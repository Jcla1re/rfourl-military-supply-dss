<?php

use App\Libraries\DemandProjection;
use App\Libraries\OrderSuggestion;
use App\Libraries\ProjectionValidation;
use App\Libraries\TrendReport;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ProjectionFixture;
use Tests\Support\ReorderFixture;

/**
 * The Validation section of Sales & Demand Trends > Projection on the in-memory 'tests' database: hand-checked
 * backtest numbers, test and voided sales left out, the sales threshold, the page and CSV, owner only, read-only,
 * and the projection and order suggestions staying as they were.
 *
 * @internal
 */
final class ProjectionValidationPageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use ProjectionFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startProjectionFixture('2026-08-15 10:00:00');
        $this->addSize('P-1', 'Pants', 'S', 10, 3);
        $this->addSize('P-2', 'Shirt', 'M', 10, 3);
        $this->addSize('P-3', 'Patch', null, 10, 3, ['supplier_id' => 'SUP-002']);
    }

    protected function tearDown(): void
    {
        $this->stopProjectionFixture();
        parent::tearDown();
    }

    /**
     * 2021-2025, one sale per item on the 15th of each month. P-1 sells 10, 20, 30, 40, 50 a month in those years,
     * P-2 1 a month (12 a year: below the threshold), P-3 (SUP-002) 2 a month (24 a year: just enough).
     */
    private function seedFiveYears(): void
    {
        foreach (range(2021, 2025) as $y) {
            foreach (range(1, 12) as $m) {
                $day = $y === 2021 && $m === 1 ? '01' : '15';
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $day), 'P-1', ($y - 2020) * 10);
                $this->sell(sprintf('%d-%02d-%s 11:00:00', $y, $m, $day), 'P-2', 1);
                $this->sell(sprintf('%d-%02d-%s 12:00:00', $y, $m, $day), 'P-3', 2);
            }
        }
    }

    private static function scope(string $type, ?string $id = null, string $label = 'Scope'): array
    {
        return ['type' => $type, 'id' => $id, 'label' => $label];
    }

    private function page(string $query): \DOMXPath
    {
        $result = $this->asOwner()->get('admin/trend-analysis?' . $query);
        $result->assertStatus(200);

        return $this->html((string) $result->response()->getBody());
    }

    private static function text(\DOMXPath $x, string $query): string
    {
        $node = $x->query($query)->item(0);

        return $node === null ? '' : trim(preg_replace('/\s+/', ' ', $node->textContent));
    }

    public function testTheBacktestNumbersByHand(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');

        $v = ProjectionValidation::build(self::scope('item', 'P-1'));

        $this->assertSame('ok', $v['status']);
        $this->assertSame(['2024', '2025', 'Both'], array_column($v['rows'], 'label'));
        [$a, $b, $both] = $v['rows'];
        // 2024: projected (10+20+30)/3 = 20, sold 40, last year 30. 2025: projected 30, sold 50, last year 40.
        $this->assertEquals([12, 20, 50, 20, 10, 25], [$a['months'], $a['mae'], $a['wape'], $a['bias'], $a['naive_mae'], $a['naive_wape']]);
        $this->assertEquals([12, 20, 40, 20, 10, 20], [$b['months'], $b['mae'], $b['wape'], $b['bias'], $b['naive_mae'], $b['naive_wape']]);
        $this->assertSame(24, $both['months']);
        $this->assertEqualsWithDelta(480 / 1080 * 100, $both['wape'], 1e-9);
        $this->assertEqualsWithDelta(240 / 1080 * 100, $both['naive_wape'], 1e-9);
        $this->assertFalse($both['beats']);
        $this->assertStringContainsString('did not beat', $v['line']);
    }

    public function testTestSalesAndVoidedSalesAreLeftOut(): void
    {
        $this->seedFiveYears();
        $this->realSales('2026-07-29');
        $projected = DemandProjection::build(self::scope('all', null, 'All items'))['months'];
        $before    = ProjectionValidation::build(self::scope('all', null, 'All items'), $projected);

        $this->sell('2023-03-15 10:00:00', 'P-1', 5000, '2023-03-16 09:00:00'); // voided, in a base year
        $this->sell('2025-05-02 10:00:00', 'P-1', 5000, '2025-05-02 11:00:00'); // voided, in a holdout year
        $this->sell('2026-08-10 10:00:00', 'P-1', 5000);                        // a test sale after the history end

        $this->assertSame($before, ProjectionValidation::build(self::scope('all', null, 'All items'), $projected));
        $this->assertCount(12, $before['ranges']);
    }

    public function testBuildOnlyReadsAndLeavesTheProjectionAndOrderSuggestionsAlone(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');
        $scope      = self::scope('all', null, 'All items');
        $projection = DemandProjection::build($scope);
        $orders     = OrderSuggestion::build($scope);

        $queries  = [];
        $listener = static function ($query) use (&$queries): void {
            $queries[] = ltrim((string) $query);
        };
        Events::on('DBQuery', $listener);
        ProjectionValidation::build($scope, $projection['months']);
        Events::removeListener('DBQuery', $listener);

        $this->assertNotSame([], $queries);
        foreach ($queries as $sql) {
            $this->assertStringStartsWith('SELECT', strtoupper($sql));
        }
        $this->assertSame($projection, DemandProjection::build($scope));
        $this->assertSame($orders, OrderSuggestion::build($scope));
        $this->assertSame(OrderSuggestion::csv($orders), (string) $this->asOwner()->get('admin/trend-analysis/projection/csv')->response()->getBody());
        // January 2027: P-1 (30+40+50)/3 = 40, plus 1 and 2.
        $this->assertSame(43.0, $projection['months'][4]['projection']);
    }

    public function testThePageShowsTheTableTheLineTheCoverageAndTheRangeName(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');
        $x = $this->page('tab=projection');

        $this->assertSame(3, $x->query('//table[@id="projValidationTable"]/tbody/tr')->length);
        $this->assertSame(24, $x->query('//table[@id="projValidationMonths"]/tbody/tr')->length);
        $this->assertStringContainsString('benchmark', self::text($x, '//*[@id="projValidationLine"]'));
        $this->assertMatchesRegularExpression('/^Actual sales fell inside this range in \d+ of 24 past months\.$/', self::text($x, '//*[@id="projCoverage"]'));
        $this->assertStringContainsString('In 95% range', self::text($x, '//table[@id="projValidationTable"]/thead'));
        $this->assertStringContainsString('80% range (Monte Carlo, 1,000 runs)', self::text($x, '//div[contains(@class,"card-head")]//p[contains(@class,"card-sub") and contains(., "Monte Carlo")]'));
        $script = self::text($x, '//script[contains(., "projectionChart")]');
        $this->assertStringContainsString('"low80"', $script);
        $this->assertStringContainsString('Past years, lowest to highest', $script, 'Min–max stays in the tooltip.');
        $this->assertStringNotContainsString('ABC', self::text($x, '//*[@id="projValidation"]'));
        $this->assertNull($x->query('//*[@id="projValidationSupplier"]')->item(0));
        $this->assertNotNull($x->query('//a[@id="projValidationCsv"]')->item(0));
    }

    public function testWithoutAHistoryEndNothingIsValidated(): void
    {
        $this->seedFiveYears();
        $x = $this->page('tab=projection');

        $message = "Set 'Official history ends' in Settings to see the validation.";
        $this->assertSame($message, self::text($x, '//*[@id="projValidationMessage"]'));
        $this->assertSame($message, self::text($x, '//*[@id="projCoverage"]'));
        $this->assertNull($x->query('//table[@id="projValidationTable"]')->item(0));
    }

    public function testOneItemOrSupplierNeedsEnoughSales(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');

        $few = $this->page('tab=projection&item=P-2');
        $this->assertSame('Too few sales to validate this item.', self::text($few, '//*[@id="projValidationMessage"]'));
        $this->assertNull($few->query('//a[@id="projValidationCsv"]')->item(0));

        $this->assertNotNull($this->page('tab=projection&item=P-3')->query('//table[@id="projValidationTable"]')->item(0), '24 a year is enough.');

        $supplier = $this->page('tab=projection&supplier=SUP-002');
        $this->assertNotNull($supplier->query('//table[@id="projValidationTable"]')->item(0));
        $this->assertSame("Supplier validation uses each item's current main supplier.", self::text($supplier, '//*[@id="projValidationSupplier"]'));

        $this->db->table('products')->where('item_id', 'P-3')->update(['supplier_id' => 'SUP-001']);
        $this->db->table('products')->where('item_id', 'P-2')->update(['supplier_id' => 'SUP-002']);
        $this->assertSame('Too few sales to validate this supplier.', self::text($this->page('tab=projection&supplier=SUP-002'), '//*[@id="projValidationMessage"]'));
    }

    public function testTheCsvListsAllItemsAndEverySupplier(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');

        $result = $this->asOwner()->get('admin/trend-analysis/projection/validation/csv');
        $result->assertStatus(200);
        $this->assertStringContainsString('sales-demand-trends-validation-all-2026-08-15.csv', $result->response()->getHeaderLine('Content-Disposition'));
        $rows = array_map(static fn ($line) => str_getcsv($line), explode("\n", trim((string) $result->response()->getBody())));

        $this->assertSame(ProjectionValidation::CSV_HEADER, $rows[0]);
        $this->assertSame(['All items', '2024', '12'], array_slice($rows[1], 0, 3));
        $scopes = array_values(array_unique(array_column(array_slice($rows, 1, 9), 0)));
        $this->assertSame(['All items', 'Quiapo Patches Co', 'Tactical Gear Inc'], $scopes);
        $this->assertContains([ProjectionValidation::SUPPLIER_NOTE], $rows);
        $this->assertContains(ProjectionValidation::CSV_MONTH_HEADER, $rows);

        $item = (string) $this->asOwner()->get('admin/trend-analysis/projection/validation/csv?item=P-1')->response()->getBody();
        $this->assertStringContainsString('"Pants (S)",2024,12,20.0,50.0,20.0,10.0,25.0,no,', $item);
        $this->assertStringNotContainsString('Tactical', $item);
    }

    public function testOnlyTheOwnerCanExportIt(): void
    {
        $this->asStaff()->get('admin/trend-analysis/projection/validation/csv')->assertRedirectTo(site_url('login'));
    }

    public function testThePdfSectionCarriesTheValidation(): void
    {
        $this->seedFiveYears();
        $this->realSales('2025-12-31');
        $scope      = self::scope('item', 'P-1', 'Pants (S)');
        $projection = DemandProjection::build($scope);
        $method     = new \ReflectionMethod(TrendReport::class, 'projection');
        $section = $method->invoke(null, ['projection' => $projection, 'validation' => ProjectionValidation::build($scope, $projection['months'])]);

        $this->assertSame(['label' => '2024', 'mae' => '20.0', 'wape' => '50.0%', 'bias' => '+20.0', 'naive_wape' => '25.0%', 'beats' => 'No'], array_slice($section['validation']['rows'][0], 0, 6));
        $this->assertMatchesRegularExpression('/^[\d,]+ – [\d,]+$/u', $section['rows'][0]['range80']);
        $this->assertSame('30 – 50', $section['rows'][4]['range'], 'The past-years range stays in the PDF (January 2027).');

        $result = $this->asOwner()->get('admin/trend-analysis/pdf?item=P-1');
        $result->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $result->response()->getBody());
    }
}
