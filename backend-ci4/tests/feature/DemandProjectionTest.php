<?php

use App\Libraries\DemandProjection;
use App\Libraries\RealSales;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ProjectionFixture;
use Tests\Support\ReorderFixture;

/**
 * Sales & Demand Trends > Projection (B5): the next 12 months from plain averages of past years (a projection, not
 * machine learning), real sales only, for all items, one item or one supplier. The averaging, the months that are
 * left out, the rolling window and the scopes. The clock is pinned (Time::setTestNow) in every test.
 *
 * @internal
 */
final class DemandProjectionTest extends CIUnitTestCase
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
        $this->startProjectionFixture('2026-01-15 10:00:00');
        $this->addSize('P-1', 'Pants', 'S', 10, 3);
        $this->addSize('P-2', 'Shirt', 'M', 10, 3);
        $this->addSize('P-3', 'Patch', null, 10, 3, ['supplier_id' => 'SUP-002']);
    }

    protected function tearDown(): void
    {
        $this->stopProjectionFixture();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers (no database)

    /** Months with sales in every month from $from to $to ('YYYY-MM'). */
    private static function shop(string $from, string $to): array
    {
        $set = [];
        for ($t = strtotime($from . '-01'); date('Y-m', $t) <= $to; $t = strtotime('+1 month', $t)) {
            $set[date('Y-m', $t)] = true;
        }

        return $set;
    }

    /** The projected month 'YYYY-MM' from project()'s result. */
    private static function at(array $p, string $ym): array
    {
        foreach (array_merge([$p['current']], $p['months']) as $m) {
            if ($m['ym'] === $ym) {
                return $m;
            }
        }
        self::fail("{$ym} is not projected");
    }

    // ---------------------------------------------------------------- the averaging (existing rule)

    public function testAMonthIsTheAverageOfTheLastThreeCompleteYearsBeforeItsOwnYear(): void
    {
        // March: 2022 is partial (data starts Mar 15), then 100, 130, 160, 190.
        $units = [2022 => [3 => 999], 2023 => [3 => 100], 2024 => [3 => 130], 2025 => [3 => 160], 2026 => [3 => 190]];
        $p     = DemandProjection::project($units, self::shop('2022-03', '2026-10'), '2022-03-15', '2026-10-31', '2026-11-15');

        $mar = self::at($p, '2027-03');
        $this->assertSame(160.0, $mar['projection'], '(190 + 160 + 130) / 3');
        $this->assertSame([130, 190], [$mar['min'], $mar['max']], 'The band is the lowest and highest of those years.');
        $this->assertSame([2026, 2025, 2024], $mar['years']);
        $this->assertSame(190, $mar['last_year'], 'Same month last year: March 2026.');
    }

    public function testAnAverageOfFewerThanThreeYearsUsesWhatThereIs(): void
    {
        $p   = DemandProjection::project([2025 => [1 => 40], 2026 => [1 => 60]], self::shop('2025-01', '2026-10'), '2025-01-01', '2026-10-31', '2026-11-15');
        $jan = self::at($p, '2027-01');

        $this->assertSame([50.0, 40, 60, [2026, 2025]], [$jan['projection'], $jan['min'], $jan['max'], $jan['years']]);
    }

    public function testAZeroMonthInACompleteYearIsRealDataAndPullsTheAverageDown(): void
    {
        // The shop sold in every month; this item did not sell in May 2025.
        $p = DemandProjection::project([2024 => [5 => 90], 2026 => [5 => 30]], self::shop('2024-01', '2026-10'), '2024-01-01', '2026-10-31', '2026-11-15');

        $this->assertSame(40.0, self::at($p, '2027-05')['projection'], '(30 + 0 + 90) / 3');
    }

    public function testMonthsAfterTheLastRecordedSaleAndThePartialMonthAreLeftOut(): void
    {
        $units = [];
        foreach ([2023, 2024, 2025, 2026] as $y) {
            foreach (range(1, 12) as $m) {
                $units[$y][$m] = ($y - 2000) * 10 + $m;
            }
        }
        // The last sale was on Nov 11 2026: November 2026 is partial, December 2026 has not happened.
        $p = DemandProjection::project($units, self::shop('2023-01', '2026-11'), '2023-01-01', '2026-11-11', '2026-11-20');

        $this->assertSame([2025, 2024, 2023], self::at($p, '2027-11')['years'], 'Nov 2026 is partial.');
        $this->assertNull(self::at($p, '2027-11')['last_year'], 'So it is no "same month last year" point either.');
        $this->assertSame([2025, 2024, 2023], self::at($p, '2026-12')['years'], 'December 2026 (next month) uses the years before 2026.');
        $this->assertSame([2026, 2025, 2024], self::at($p, '2027-10')['years'], 'Oct 2026 is complete.');
    }

    public function testTheLastMonthCountsWhenTheLastSaleWasOnItsLastDay(): void
    {
        $this->assertTrue(DemandProjection::isCompleteMonth(2026, 10, self::shop('2023-01', '2026-10'), '2023-01-01', '2026-10-31'));
        $this->assertFalse(DemandProjection::isCompleteMonth(2026, 10, self::shop('2023-01', '2026-10'), '2023-01-01', '2026-10-30'));
    }

    public function testTheFirstMonthIsPartialUnlessTheFirstSaleWasOnThe1st(): void
    {
        $shop = self::shop('2024-03', '2026-10');

        $this->assertFalse(DemandProjection::isCompleteMonth(2024, 3, $shop, '2024-03-02', '2026-10-31'));
        $this->assertTrue(DemandProjection::isCompleteMonth(2024, 3, $shop, '2024-03-01', '2026-10-31'));
        $this->assertTrue(DemandProjection::isCompleteMonth(2024, 4, $shop, '2024-03-20', '2026-10-31'));
    }

    public function testAMonthWithNoSalesAtAllIsNotDataAndIsSkipped(): void
    {
        $shop = self::shop('2023-01', '2026-10');
        unset($shop['2025-05']); // the shop was closed
        $p = DemandProjection::project([2023 => [5 => 10], 2024 => [5 => 20], 2025 => [5 => 0], 2026 => [5 => 30]], $shop, '2023-01-01', '2026-10-31', '2026-11-15');

        $this->assertSame([2026, 2024, 2023], self::at($p, '2027-05')['years']);
        $this->assertSame(20.0, self::at($p, '2027-05')['projection']);
    }

    public function testAMonthWithNoCompleteYearHasNoProjection(): void
    {
        $p = DemandProjection::project([2026 => [1 => 50, 11 => 5]], self::shop('2026-01', '2026-11'), '2026-01-01', '2026-11-05', '2026-11-20');

        $this->assertSame(50.0, self::at($p, '2027-01')['projection']);
        $this->assertNull(self::at($p, '2027-11')['projection'], 'November 2026 is partial.');
        $this->assertSame([null, null, []], [self::at($p, '2026-12')['min'], self::at($p, '2026-12')['max'], self::at($p, '2026-12')['years']]);
    }

    public function testNoSalesAtAllMeansNoProjection(): void
    {
        $p = DemandProjection::assemble([], [], null, null, '2026-11-20');

        $this->assertFalse($p['hasData']);
        $this->assertSame(array_fill(0, 12, null), $p['projection']);
        $this->assertNull($p['busiest']);
    }

    // ---------------------------------------------------------------- the rolling 12 months

    public function testTheTwelveMonthsStartNextMonthAndRollAcrossTheYear(): void
    {
        $dec = DemandProjection::targets('2026-12-31');
        $this->assertSame([2026, 12], $dec['current']);
        $this->assertSame([2027, 1], $dec['next'][0]);
        $this->assertSame([2027, 12], $dec['next'][11]);

        $jan = DemandProjection::targets('2027-01-01');
        $this->assertSame([2027, 1], $jan['current']);
        $this->assertSame([[2027, 2], [2028, 1]], [$jan['next'][0], $jan['next'][11]]);

        $p = DemandProjection::assemble([], [], null, null, '2026-12-31');
        $this->assertSame(['Jan 2027', 'Feb 2027'], array_slice($p['labels'], 0, 2));
        $this->assertSame('Dec 2027', $p['labels'][11]);
        $this->assertSame('Projected items sold per month · All items · Jan 2027 – Dec 2027 (next 12 months)', $p['title']);
    }

    public function testEachTargetMonthUsesTheYearsBeforeItsOwnYear(): void
    {
        $units = [2024 => [1 => 10, 12 => 100], 2025 => [1 => 20, 12 => 200], 2026 => [1 => 30, 12 => 300]];
        $p     = DemandProjection::project($units, self::shop('2024-01', '2026-12'), '2024-01-01', '2026-12-31', '2027-01-10');

        $this->assertSame([2026, 2025, 2024], self::at($p, '2027-12')['years'], 'December 2027: 2024-2026.');
        $this->assertSame([2027, 1], [$p['current']['year'], $p['current']['month']], 'The current month is January 2027…');
        $this->assertSame(20.0, $p['current']['projection'], '…projected from January 2024-2026 (not drawn).');
        $this->assertSame([2026, 2025, 2024], self::at($p, '2028-01')['years'], 'January 2028: 2027 has no data, so 2024-2026.');
    }

    public function testTheCurrentMonthIsProjectedButNotInTheChart(): void
    {
        $p = DemandProjection::assemble([2025 => [11 => 30]], self::shop('2025-01', '2025-12'), '2025-01-01', '2025-12-31', '2026-11-20');

        $this->assertSame('2026-11', $p['current']['ym']);
        $this->assertSame(30.0, $p['current']['projection']);
        $this->assertNotContains('Nov 2026', $p['labels']);
        $this->assertCount(12, $p['projection']);
    }

    // ---------------------------------------------------------------- real sales: the gap is no data

    public function testBothSettingsEmptyIsTodaysRule(): void
    {
        $shop = self::shop('2023-01', '2026-11');
        foreach ([[2026, 11], [2026, 8], [2025, 3]] as [$y, $m]) {
            $this->assertSame(
                DemandProjection::isCompleteMonth($y, $m, $shop, '2023-01-01', '2026-11-30'),
                DemandProjection::isCompleteMonth($y, $m, $shop, '2023-01-01', '2026-11-30', ['end' => null, 'start' => null])
            );
        }
    }

    public function testMonthsInTheGapAreLeftOutNotCountedAsZero(): void
    {
        // History ends Jul 29 2026; test sales in November; real use not started.
        $real  = ['end' => '2026-07-29', 'start' => null];
        $shop  = self::shop('2023-01', '2026-07') + ['2026-11' => true];
        $units = [2023 => [11 => 30, 6 => 10], 2024 => [11 => 60, 6 => 20], 2025 => [11 => 90, 6 => 30], 2026 => [11 => 3, 6 => 40]];
        $p     = DemandProjection::project($units, $shop, '2023-01-01', '2026-07-29', '2026-12-03', $real);

        $this->assertSame([2025, 2024, 2023], self::at($p, '2027-11')['years'], 'November 2026 (test sales) is no data.');
        $this->assertSame(60.0, self::at($p, '2027-11')['projection']);
        $this->assertNull(self::at($p, '2027-11')['last_year']);
        $this->assertSame([2026, 2025, 2024], self::at($p, '2027-06')['years'], 'June 2026 is real and complete.');
        $this->assertSame(40, self::at($p, '2027-06')['last_year']);
        $this->assertSame([2025, 2024, 2023], self::at($p, '2027-07')['years'], 'July 2026 is partial (history ends on the 29th).');
        $this->assertNull(self::at($p, '2027-07')['last_year']);
        $this->assertNull(self::at($p, '2027-08')['last_year'], 'August 2026 is in the gap: no point on the chart.');
    }

    public function testTheHistoryEndMonthCountsWhenItEndsOnItsLastDay(): void
    {
        $shop = self::shop('2023-01', '2026-07');

        $this->assertTrue(DemandProjection::isCompleteMonth(2026, 7, $shop, '2023-01-01', '2026-07-31', ['end' => '2026-07-31', 'start' => null]));
        $this->assertFalse(DemandProjection::isCompleteMonth(2026, 7, $shop, '2023-01-01', '2026-07-31', ['end' => '2026-07-30', 'start' => null]));
    }

    public function testTheRealUseMonthIsPartialUnlessItStartsOnThe1st(): void
    {
        $shop = self::shop('2023-01', '2027-03');
        $end  = '2026-07-31';

        $this->assertFalse(DemandProjection::isCompleteMonth(2026, 12, $shop, '2023-01-01', '2027-03-31', ['end' => $end, 'start' => '2026-12-10']));
        $this->assertTrue(DemandProjection::isCompleteMonth(2026, 12, $shop, '2023-01-01', '2027-03-31', ['end' => $end, 'start' => '2026-12-01']));
        $this->assertFalse(DemandProjection::isCompleteMonth(2026, 9, $shop, '2023-01-01', '2027-03-31', ['end' => $end, 'start' => '2026-12-01']), 'Inside the gap.');
        $this->assertTrue(DemandProjection::isCompleteMonth(2027, 1, $shop, '2023-01-01', '2027-03-31', ['end' => $end, 'start' => '2026-12-10']), 'After real use starts.');
        $this->assertTrue(DemandProjection::isCompleteMonth(2026, 6, $shop, '2023-01-01', '2027-03-31', ['end' => $end, 'start' => '2026-12-10']), 'Before the history ends.');
    }

    public function testTheDatabaseLeavesOutTestSalesAndVoidedSales(): void
    {
        Time::setTestNow('2026-12-03 10:00:00', 'Asia/Manila');
        foreach ([2023, 2024, 2025] as $y) {
            foreach (range(1, 12) as $m) {
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $m === 1 && $y === 2023 ? '01' : '15'), 'P-1', 10);
            }
        }
        foreach (range(1, 6) as $m) {
            $this->sell(sprintf('2026-%02d-15 10:00:00', $m), 'P-1', 10);
        }
        $this->sell('2026-07-29 10:00:00', 'P-1', 10);
        $this->sell('2026-11-30 10:00:00', 'P-1', 500);                        // a test sale, on the month's last day
        $this->sell('2025-11-20 10:00:00', 'P-1', 900, '2025-11-21 10:00:00'); // voided

        $before = DemandProjection::build(['type' => 'item', 'id' => 'P-1', 'label' => 'Pants (S)']);
        $this->assertSame([2026, 2025, 2024], self::at($before, '2027-11')['years'], 'No settings: November 2026 counts (as before B5).');

        $this->realSales('2026-07-29');
        $after = DemandProjection::build(['type' => 'item', 'id' => 'P-1', 'label' => 'Pants (S)']);
        $nov   = self::at($after, '2027-11');
        $this->assertSame([2025, 2024, 2023], $nov['years'], 'The test-sale month is left out…');
        $this->assertSame(10.0, $nov['projection'], '…and the voided 900 never counts.');
        $this->assertSame([2026, 2025, 2024], self::at($after, '2027-06')['years']);
    }

    // ---------------------------------------------------------------- scopes

    public function testASuppliersProjectionIsTheSumOfItsItems(): void
    {
        $this->seedThreeYears();
        $sup  = DemandProjection::build(['type' => 'supplier', 'id' => 'SUP-001', 'label' => 'Tactical Gear Inc']);
        $p1   = DemandProjection::build(['type' => 'item', 'id' => 'P-1', 'label' => 'Pants (S)']);
        $p2   = DemandProjection::build(['type' => 'item', 'id' => 'P-2', 'label' => 'Shirt (M)']);
        $p3   = DemandProjection::build(['type' => 'item', 'id' => 'P-3', 'label' => 'Patch']);
        $all  = DemandProjection::build();

        foreach (range(0, 11) as $i) {
            $this->assertEqualsWithDelta($p1['projection'][$i] + $p2['projection'][$i], $sup['projection'][$i], 0.0001, "month {$i}");
            $this->assertEqualsWithDelta($p1['projection'][$i] + $p2['projection'][$i] + $p3['projection'][$i], $all['projection'][$i], 0.0001);
        }
        $this->assertEqualsWithDelta($p1['current']['projection'] + $p2['current']['projection'], $sup['current']['projection'], 0.0001);
        $this->assertSame(240.0, self::at($p1, '2026-12')['projection'], 'P-1 in December: (120 + 240 + 360) / 3.');
        $this->assertSame(7.0, self::at(DemandProjection::build(['type' => 'supplier', 'id' => 'SUP-002', 'label' => 'Quiapo']), '2026-12')['projection']);
        $this->assertStringContainsString('· Tactical Gear Inc · Feb 2026 – Jan 2027 (next 12 months)', $sup['title']);
    }

    public function testAnItemsQuietMonthIsAZero(): void
    {
        $this->seedThreeYears();
        $this->addSize('P-9', 'Belt', null, 0, 0);
        $this->sell('2025-06-15 09:00:00', 'P-9', 9);

        $p = DemandProjection::build(['type' => 'item', 'id' => 'P-9', 'label' => 'Belt']);
        $this->assertSame(3.0, self::at($p, '2026-06')['projection'], '(9 + 0 + 0) / 3: the other years are real zeros.');
        $this->assertSame(0.0, self::at($p, '2026-05')['projection']);
    }

    public function testNoMainSupplierScope(): void
    {
        $this->seedThreeYears();
        $this->addSize('P-8', 'Cap', null, 5, 2, ['supplier_id' => 'GONE']); // a supplier that no longer exists
        foreach ([2023, 2024, 2025] as $y) {
            $this->sell("{$y}-03-15 09:00:00", 'P-8', 6);
        }

        $none = DemandProjection::build(['type' => 'none', 'id' => DemandProjection::NONE, 'label' => 'No main supplier']);
        $this->assertSame(6.0, self::at($none, '2026-03')['projection']);
        $this->assertSame(0.0, self::at($none, '2026-04')['projection']);
    }

    // ---------------------------------------------------------------- the page

    private function page(string $query): string
    {
        return (string) $this->asOwner()->get('admin/trend-analysis?' . $query)->response()->getBody();
    }

    public function testTheProjectionTabShowsTheRollingChartAndTheMethod(): void
    {
        $this->seedThreeYears();
        $html = $this->page('tab=projection');
        $x    = $this->html($html);

        $this->assertFalse($x->query('//section[@data-panel="projection"]')->item(0)->hasAttribute('hidden'));
        $this->assertNotNull($x->query('//section[@data-panel="projection"]//canvas[@id="projectionChart"]')->item(0));
        $this->assertSame('Projected items sold per month · All items · Feb 2026 – Jan 2027 (next 12 months)', trim($x->query('//h6[@id="projTitle"]')->item(0)->textContent));
        $this->assertStringContainsString('last 3 complete years', $x->query('//*[@id="projMethod"]')->item(0)->textContent);
        $this->assertStringContainsString('"lastYearName":"Same month last year"', $html, 'The chart data carries the new series name.');
        $this->assertStringContainsString("proj.lastYearName", $html);
        $this->assertStringNotContainsString(' actual', $x->query('//script[contains(., "projectionChart")]')->item(0)->textContent);
        $this->assertStringContainsString('a projection, not AI', $x->query('//*[@id="projHow"]')->item(0)->textContent);
    }

    public function testThePeakBoxesAndTheSuggestedStockLineAreGone(): void
    {
        $this->seedThreeYears();
        foreach (['tab=projection', 'tab=projection&item=P-1', 'tab=projection&supplier=SUP-001'] as $q) {
            $html = $this->page($q);
            $this->assertStringNotContainsString('Expected peak in', $html, $q);
            $this->assertStringNotContainsString('Suggested stock for', $html, $q);
            $this->assertStringNotContainsString('projPeaks', $html, $q);
        }
    }

    public function testTheHeaderControlsAreHiddenOnTheProjectionTabOnly(): void
    {
        $this->seedThreeYears();
        $proj = $this->html($this->page('tab=projection'));
        $this->assertNull($proj->query('//form[@id="taFilters"]')->item(0), 'No header Year / item / Export PDF.');
        $this->assertNotNull($proj->query('//form[@id="projFilters"]//input[@id="taItemSearch"]')->item(0), 'The item search is in the tab.');
        $this->assertNotNull($proj->query('//form[@id="projFilters"]//select[@name="supplier"]')->item(0));
        $this->assertSame(1, $proj->query('//input[@id="taItemSearch"]')->length, 'One picker on the page.');
        $this->assertStringContainsString('admin/trend-analysis/projection/csv', $proj->query('//a[@id="projExportCsv"]')->item(0)->getAttribute('href'));
        $this->assertStringContainsString('admin/trend-analysis/pdf', $proj->query('//a[@id="projExportPdf"]')->item(0)->getAttribute('href'));

        foreach (['overview', 'products', 'abc', 'daily'] as $tab) {
            $x = $this->html($this->page('tab=' . $tab));
            $this->assertNotNull($x->query('//form[@id="taFilters"]//select[@name="year"]')->item(0), $tab);
            $this->assertNotNull($x->query('//form[@id="taFilters"]//input[@id="taItemSearch"]')->item(0), $tab);
            $this->assertNull($x->query('//a[@id="projExportCsv"]')->item(0), $tab);
            $panels = $x->query('//section[contains(@class,"ta-panel") and not(@hidden)]');
            $this->assertSame(1, $panels->length, $tab);
            $this->assertSame($tab, $panels->item(0)->getAttribute('data-panel'));
        }
    }

    public function testTheSupplierSelectListsMainSuppliersAndNoMainSupplierOnlyWhenNeeded(): void
    {
        $x       = $this->html($this->page('tab=projection'));
        $options = array_map(static fn ($o) => $o->getAttribute('value'), iterator_to_array($x->query('//select[@id="projSupplier"]/option')));
        $this->assertSame(['', 'SUP-002', 'SUP-001'], $options, 'All suppliers, then by name (Quiapo Patches Co, Tactical Gear Inc).');

        $this->addSize('P-8', 'Cap', null, 5, 2, ['supplier_id' => null]);
        $x       = $this->html($this->page('tab=projection'));
        $options = array_map(static fn ($o) => $o->getAttribute('value'), iterator_to_array($x->query('//select[@id="projSupplier"]/option')));
        $this->assertSame('_none', end($options));
    }

    public function testTheYellowNoteShowsOnlyWhenTheHistoryEndIsSetAndRealUseIsNot(): void
    {
        $this->assertNull($this->html($this->page('tab=projection'))->query('//*[@id="projRealNote"]')->item(0));

        $this->realSales('2025-07-29');
        $note = $this->html($this->page('tab=projection'))->query('//*[@id="projRealNote"]')->item(0);
        $this->assertSame("Sales after Jul 29, 2025 aren't used until 'Real use starts' is set in Settings › DSS Parameters.", trim($note->textContent));

        $this->realSales('2025-07-29', '2025-12-01');
        $this->assertNull($this->html($this->page('tab=projection'))->query('//*[@id="projRealNote"]')->item(0));
    }

    public function testBadParametersFallBackToAllItems(): void
    {
        $this->seedThreeYears();
        foreach (['tab=projection&item=NOPE', 'tab=projection&supplier=%3Cscript%3E', 'tab=projection&supplier[]=x&item[]=y', 'tab=projection&supplier=' . str_repeat('A', 300)] as $q) {
            $result = $this->asOwner()->get('admin/trend-analysis?' . $q);
            $result->assertStatus(200);
            $title = trim($this->html((string) $result->response()->getBody())->query('//h6[@id="projTitle"]')->item(0)->textContent);
            $this->assertStringContainsString('· All items ·', $title, $q);
        }
        // Both: the item wins.
        $title = trim($this->html($this->page('tab=projection&item=P-1&supplier=SUP-002'))->query('//h6[@id="projTitle"]')->item(0)->textContent);
        $this->assertStringContainsString('· Pants (S) ·', $title);
    }

    public function testNamesAreEscaped(): void
    {
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['company_name' => '<b>Evil</b> & Co']);
        $html = $this->page('tab=projection&supplier=SUP-002');

        $this->assertStringNotContainsString('<b>Evil</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Evil&lt;/b&gt; &amp; Co', $html);
    }

    public function testOnlyTheOwnerCanOpenIt(): void
    {
        foreach (['admin/trend-analysis?tab=projection', 'admin/trend-analysis/projection/csv'] as $url) {
            $this->asStaff()->get($url)->assertRedirectTo(site_url('login'));
        }
    }

    public function testWithoutHistoryThePageSaysThereIsNotEnough(): void
    {
        $x = $this->html($this->page('tab=projection'));

        $this->assertStringContainsString('Not enough sales history yet to project', $x->query('//*[@id="projEmpty"]')->item(0)->textContent);
        $this->assertNull($x->query('//canvas[@id="projectionChart"]')->item(0));
    }

    public function testRealSalesRuleBuildsBoundValues(): void
    {
        $sql = RealSales::apply(db_connect()->table('sales_transaction st')->select('st.sales_id'), 'st', ['end' => '2026-07-29', 'start' => '2026-12-01'])->getCompiledSelect();

        $this->assertStringContainsString("'2026-07-30 00:00:00'", $sql);
        $this->assertStringContainsString("'2026-12-01 00:00:00'", $sql);
        $this->assertStringContainsString('voided_at IS NULL', $sql);
    }
}
