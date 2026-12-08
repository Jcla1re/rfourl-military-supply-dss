<?php

namespace Tests\Unit;

use App\Libraries\AccountingReports;
use App\Libraries\SupplierTrend;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\SupplierTrendFixture;

/**
 * Trend Analysis > Suppliers (B4): the numbers. Sales add up to Reports' net sales to the centavo, purchases to the
 * Purchases Journal, ISO weeks across a new year, rolling windows, same-days comparisons, the orders-start shading,
 * colours, and the rows of the table. "Today" is frozen at 2026-12-02 (Time::setTestNow) in every test.
 *
 * @internal
 */
final class SupplierTrendTest extends CIUnitTestCase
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
        $this->stItem('A-2', 'SUP-001', 'Pants');
        $this->stItem('B-1', 'SUP-002', 'Patch');
        $this->stItem('N-1', null, 'Loose');
    }

    protected function tearDown(): void
    {
        $this->tearDownSupplierTrend();
        parent::tearDown();
    }

    private function build(string $group = 'm', string $end = '', string $supplier = 'all', ?string $today = null): array
    {
        return SupplierTrend::build(['group' => $group, 'end' => $end, 'supplier' => $supplier], $today);
    }

    private function row(array $d, string $key): ?array
    {
        foreach ($d['table'] as $r) {
            if ($r['key'] === $key) {
                return $r;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ sales = Reports' net sales

    public function testAllSupplierSalesEqualReportsNetSalesToTheCentavo(): void
    {
        // A discounted sale with lines from 2 suppliers (1,000.00 + 333.33 - 10% set discount of 133.33).
        $this->stSale('2026-11-03', [['A-1', 2, 500.00], ['B-1', 1, 333.33]], 133.33);
        // Like #654: the lines add up to 1,959.98, the receipt says 1,960.00.
        $this->stSale('2026-11-10', [['A-1', 1, 979.99], ['B-1', 1, 979.99]], 0, 1960.00);
        // Three equal lines and an odd total, so the shares need rounding.
        $this->stSale('2026-11-20', [['A-1', 1, 100], ['A-2', 1, 100], ['B-1', 1, 100]], 0.01);
        $this->stSale('2026-10-01', [['N-1', 1, 77.77]]);

        foreach ([['m', '2026-12-31', '2026-01-01'], ['w', '2026-12-06', '2026-09-14']] as [$g, , $from]) {
            $d     = $this->build($g);
            $net   = AccountingReports::salesJournal($d['window']['from'], $d['window']['to'])['total']['net'];
            $this->assertSame($from, $d['window']['from']);
            $this->assertSame((int) round($net * 100), $d['total']['cents'], "{$g}: the all-supplier total is Reports' net sales");
            $this->assertSame((int) round($net * 100), array_sum(array_column($d['table'], 'cents')));
        }

        // Each sale's lines add up exactly to its total_amount.
        $lines = SupplierTrend::saleLines('2026-11-10', '2026-11-10');
        $this->assertSame(196000, array_sum(array_column($lines, 'cents')));
        $lines = SupplierTrend::saleLines('2026-11-03', '2026-11-03');
        $this->assertSame(120000, array_sum(array_column($lines, 'cents')));
        $this->assertSame([90000, 30000], array_column($lines, 'cents'), 'The discount is shared by line amount.');
    }

    public function testSplitSalePutsTheRoundingRemainderOnTheLargestLine(): void
    {
        $l = static fn (int $q, float $p) => ['quantity_sold' => $q, 'selling_price' => $p];

        $this->assertSame([33334, 33333, 33333], SupplierTrend::splitSale(1000.00, [$l(1, 100), $l(1, 100), $l(1, 100)]));
        $this->assertSame([97998, 98002], SupplierTrend::splitSale(1960.00, [$l(3, 326.66), $l(3, 326.67)]));
        $this->assertSame(196000, array_sum(SupplierTrend::splitSale(1960.00, [$l(3, 326.66), $l(3, 326.67)])));
        $this->assertSame([], SupplierTrend::splitSale(10.0, []));
    }

    public function testASaleWhoseLinesAddUpToZeroPutsItsWholeTotalOnTheFirstLine(): void
    {
        $l = static fn (int $q, float $p) => ['quantity_sold' => $q, 'selling_price' => $p];
        $this->assertSame([5000, 0], SupplierTrend::splitSale(50.00, [$l(1, 0), $l(2, 0)]));

        $this->stSale('2026-11-05', [['B-1', 1, 0], ['A-1', 1, 0]], 0, 50.00);
        $d = $this->build();
        $this->assertSame(5000, $this->row($d, 'SUP-002')['cents']);
        $this->assertSame(0, $this->row($d, 'SUP-001')['cents'], 'Its pieces still count; its share of the money is 0.');
        $this->assertSame(5000, (int) round(AccountingReports::salesJournal($d['window']['from'], $d['window']['to'])['total']['net'] * 100));
    }

    public function testVoidedSalesAreLeftOut(): void
    {
        $this->stSale('2026-11-03', [['A-1', 1, 100]]);
        $this->stSale('2026-11-03', [['A-1', 5, 100]], 0, null, true);

        $d = $this->build();
        $this->assertSame(10000, $d['total']['cents']);
        $this->assertSame(1, $d['total']['units']);
    }

    public function testItemsWithNoMainSupplierGoToTheirOwnRowAndCard(): void
    {
        $this->stSale('2026-11-03', [['N-1', 2, 50], ['A-1', 1, 100]]);
        $this->stItem('X-1', 'SUP-999'); // a supplier id that does not exist
        $this->stSale('2026-11-04', [['X-1', 1, 30]]);

        $d    = $this->build();
        $none = $this->row($d, SupplierTrend::NONE_KEY);
        $this->assertSame(13000, $none['cents']);
        $this->assertSame('No main supplier', $none['name']);
        $this->assertSame(13000, $d['none_cents']);
        $this->assertSame(SupplierTrend::NONE_KEY, end($d['table'])['key'], 'Listed last.');
        $this->assertContains('No main supplier', array_column($d['sales_series'], 'name'));
        $this->assertSame('Tactical Gear Inc', $d['top']['name'], 'Top supplier is never "No main supplier".');
    }

    // ------------------------------------------------------------------ purchases = the Purchases Journal

    public function testPurchasesEqualThePurchasesJournal(): void
    {
        $this->stOrder('SO-1', 'SUP-001', 'Delivered', '2026-11-08', '2026-11-12 15:00:00', '2026-11-12', [['A-1', 10, 10, 50.00], ['A-2', 4, null, 25.50]]);
        $this->stOrder('SO-2', 'SUP-002', 'Delivered', '2026-11-09', null, '2026-11-15', [['B-1', 10, 6, 20.00]]);   // partial; no received_at
        $this->stOrder('SO-3', 'SUP-001', 'Shipped', '2026-11-10', null, null, [['A-1', 5, 5, 50.00]]);
        $this->stOrder('SO-4', 'SUP-001', 'Cancelled', '2026-11-10', null, null, [['A-1', 5, null, 50.00]]);

        $d       = $this->build();
        $journal = AccountingReports::purchasesJournal($d['window']['from'], $d['window']['to']);
        $this->assertSame((int) round($journal['total']['amount'] * 100), $d['total']['cents_in']);
        $this->assertSame(72200, $d['total']['cents_in'], '500 + 102 + 120 (6 shipped of 10)');
        $this->assertSame(2, $d['total']['orders']);

        $one = $this->row($d, 'SUP-001');
        $this->assertSame(14, $one['units_in']);
        $this->assertSame(1, $one['orders'], 'Only Delivered orders.');
        $this->assertSame('2026-11-12', $one['last']);
        $two = $this->row($d, 'SUP-002');
        $this->assertSame(6, $two['units_in'], 'A partial delivery counts what was shipped.');
        $this->assertSame('2026-11-15', $two['last'], 'No received_at: the delivery date.');
    }

    public function testASupplierWithPurchasesButNoSalesIsInTheTable(): void
    {
        $this->stSale('2026-11-03', [['A-1', 1, 100]]);
        $this->stOrder('SO-1', 'SUP-002', 'Delivered', '2026-11-08', '2026-11-12 09:00:00', '2026-11-12', [['B-1', 3, 3, 10]]);

        $row = $this->row($this->build(), 'SUP-002');
        $this->assertNotNull($row);
        $this->assertSame(0, $row['cents']);
        $this->assertSame(3000, $row['cents_in']);
    }

    public function testPurchasesFromASupplierThatNoLongerExistsAreAnUnknownSupplier(): void
    {
        $this->stOrder('SO-1', 'SUP-GONE', 'Delivered', '2026-11-08', '2026-11-12 09:00:00', '2026-11-12', [['B-1', 3, 3, 10]]);

        $d   = $this->build();
        $row = $this->row($d, 'SUP-GONE');
        $this->assertSame('Unknown supplier (SUP-GONE)', $row['name']);
        $this->assertSame(3000, $row['cents_in']);
        // Charts name only the top 6 by all-time sales; an unknown supplier has none, so it is in "Other suppliers".
        $this->assertSame([SupplierTrend::OTHER_NAME], array_column($d['buy_series'], 'name'), 'Charts and legend.');
        $this->assertSame([30.0], array_values(array_filter($d['buy_series'][0]['values'], static fn ($v) => $v > 0)));
        $this->assertArrayNotHasKey('SUP-GONE', $d['options'], 'Not in the supplier select.');

        $csv = array_map('str_getcsv', array_filter(explode("\n", trim(substr(SupplierTrend::csv($d), 3)))));
        $nov = array_values(array_filter($csv, static fn ($l) => $l[0] === '2026-11-01' && $l[2] === 'Unknown supplier (SUP-GONE)'));
        $this->assertSame([['2026-11-01', '2026-11-30', 'Unknown supplier (SUP-GONE)', 'no', 'no', '0', '0.00', '3', '30.00', '1', '', '', '', '', '']], $nov, 'No sample loaded: the sample_* columns are empty.');
    }

    public function testTheRealDataWindowIsTheRealSalesRule(): void
    {
        $none = ['end' => null, 'start' => null];
        $gap  = ['end' => '2026-07-29', 'start' => null];
        $both = ['end' => '2026-07-29', 'start' => '2026-12-10'];
        $this->assertTrue(SupplierTrend::isRealDate('2026-11-08', $none), 'No history end: every date counts.');
        $this->assertTrue(SupplierTrend::isRealDate('2026-07-29', $gap));
        $this->assertFalse(SupplierTrend::isRealDate('2026-07-30', $gap), 'After the history end: test data.');
        $this->assertFalse(SupplierTrend::isRealDate('2026-12-09', $both));
        $this->assertTrue(SupplierTrend::isRealDate('2026-12-10', $both), 'From Real use starts on.');

        $this->assertSame([['2026-01-01', '2026-12-31']], SupplierTrend::realRanges('2026-01-01', '2026-12-31', $none));
        $this->assertSame([['2026-01-01', '2026-07-29']], SupplierTrend::realRanges('2026-01-01', '2026-12-31', $gap));
        $this->assertSame([['2026-01-01', '2026-07-29'], ['2026-12-10', '2026-12-31']], SupplierTrend::realRanges('2026-01-01', '2026-12-31', $both));
        $this->assertSame([], SupplierTrend::realRanges('2026-08-01', '2026-11-30', $gap), 'A window wholly in the gap: no official dates.');
        $this->assertSame([['2026-12-10', '2026-12-20']], SupplierTrend::realRanges('2026-12-01', '2026-12-20', $both));
    }

    public function testTestSalesAndOrdersAfterTheHistoryEndAreLeftOut(): void
    {
        $this->stOrder('SO-9', 'SUP-001', 'Delivered', '2026-11-08', '2026-11-12 09:00:00', '2026-11-12', [['B-1', 3, 3, 10]]);
        $before = $this->build();
        $this->assertGreaterThan(0, $before['total']['cents_in'], 'No setting: the order counts.');
        $this->stSetting('sales_history_end', '2026-07-29');
        $d = $this->build();
        $this->assertSame(0, $d['total']['cents_in'], 'After the history end: a test order, not shown.');
        $this->assertSame([], SupplierTrend::saleLines('2026-07-30', '2026-12-02'), 'Test sales: not shown.');
        $this->assertNull($d['orders_start']);
        $this->assertTrue($d['journal_match']);
    }

    public function testSafeDefusesFormulasAfterLeadingWhitespaceToo(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', ' =HYPERLINK("http://x","y")', "  \t+1", "\tTab Co", "\rCR Co", "\n=1"] as $bad) {
            $this->assertSame("'" . $bad, SupplierTrend::safe($bad), json_encode($bad));
        }
        foreach (['', '   ', 'Tactical Gear Inc', 'A-1 Supply', 'Co = Ltd', 'x@y.com'] as $ok) {
            $this->assertSame($ok, SupplierTrend::safe($ok), json_encode($ok));
        }
    }

    public function testThePdfChartLegendMarksSampleSuppliers(): void
    {
        $svg = \App\Libraries\SupplierTrendPdfCharts::stackedColumns(['Nov'], [
            ['name' => 'Real Co', 'color' => '#4B6A3F', 'sample' => false, 'values' => [10.0]],
            ['name' => 'Sample Co', 'color' => '#C08A2E', 'sample' => true, 'values' => [5.0]],
        ]);
        $this->assertStringContainsString('>Sample Co (Sample)</text>', $svg);
        $this->assertStringContainsString('>Real Co</text>', $svg);
    }

    // ------------------------------------------------------------------ periods and windows

    public function testAnIsoWeekRunsAcrossTheNewYear(): void
    {
        $this->assertSame('2026-12-28', SupplierTrend::periodStart('2027-01-03', 'w'));
        $this->assertSame('2026-12-28', SupplierTrend::periodStart('2026-12-28', 'w'));
        $this->assertSame('2027-01-04', SupplierTrend::periodStart('2027-01-04', 'w'));

        $this->stSale('2026-12-30', [['A-1', 1, 100]]);
        $this->stSale('2027-01-02', [['A-1', 2, 100]]);
        $d    = $this->build('w', '', 'all', '2027-01-02');
        $last = end($d['periods']);
        $this->assertSame('2026-12-28', $last['key']);
        $this->assertSame('2027-01-02', $last['end']);
        $this->assertTrue($last['so_far']);
        $this->assertSame([30000], array_values($this->row($d, 'SUP-001')['per']));
    }

    public function testTodayComesFromTimeNowAndARolling12MonthsOnJan5StartsInFebruary(): void
    {
        Time::setTestNow('2027-01-05 09:00:00');
        $d = SupplierTrend::build(SupplierTrend::params(['group' => 'm']));

        $this->assertSame('2027-01-05', SupplierTrend::today());
        $this->assertSame('2026-02-01', $d['window']['from']);
        $this->assertSame('2027-01-05', $d['window']['to']);
        $this->assertCount(12, $d['periods']);
        $this->assertSame('Feb 1, 2026 – Jan 5, 2027', $d['window']['label']);
    }

    public function testTheDefaultWindowsEndTodayAndCompareWithTheSameDays(): void
    {
        $this->stSale('2025-03-01', [['A-1', 1, 100]]);
        $w = $this->build('w');
        $this->assertSame('Sep 14 – Dec 2, 2026', $w['window']['label']);
        $this->assertCount(12, $w['periods']);
        $this->assertTrue($w['periods'][11]['so_far']);
        $this->assertSame('Jun 22 – Sep 9, 2026', $w['compare']['label']);
        $this->assertTrue($w['compare']['same_days']);

        $m = $this->build('m');
        $this->assertSame('Jan 1 – Dec 2, 2026', $m['window']['label']);
        $this->assertSame('Jan 1 – Dec 2, 2025', $m['compare']['label']);

        $y = $this->build('y');
        $this->assertSame('2025-01-01', $y['window']['from']);
        $this->assertSame('2025 – 2026', $y['window']['label'], 'Yearly: first sale year – this year.');
        $this->assertTrue(end($y['periods'])['so_far'], 'This year is still "so far".');
        $this->assertSame('sales-demand-trends-suppliers-y-2025_2026.csv', SupplierTrend::fileName($y, 'csv'));
        $this->assertSame('sales-demand-trends-suppliers-m-2026-01-01_2026-12-02.pdf', SupplierTrend::fileName($m, 'pdf'));
        $this->assertSame('2026', SupplierTrend::yearsLabel('2026-01-01', '2026-12-02'));
        $this->assertCount(2, $y['periods']);
        $this->assertSame(['2026-01-01', '2026-12-02', '2025-01-01', '2025-12-02'], [$y['compare']['cur_from'], $y['compare']['cur_to'], $y['compare']['from'], $y['compare']['to']]);
        $this->assertSame('vs 2025', $y['vs_header']);
        $this->assertSame('Jan 1 – Dec 2, 2025 (same days)', $y['vs_sub']);
        $this->assertSame('vs prev. period', $w['vs_header'], 'Weekly: the 12 weeks before.');
        $this->assertSame('Jun 22 – Sep 9, 2026 (same days)', $w['vs_sub']);
        $this->assertFalse($y['window']['can_prev']);
        $this->assertFalse($y['window']['can_next']);
    }

    public function testAPastCompleteWindowComparesWithTheFullWindowBefore(): void
    {
        $this->stSale('2024-01-05', [['A-1', 1, 100]]);
        $d = $this->build('w', '2026-09-01');
        $this->assertSame('2026-06-15', $d['window']['from']);
        $this->assertSame('2026-09-06', $d['window']['to']);
        $this->assertFalse($d['window']['partial']);
        $this->assertSame('Mar 23 – Jun 14, 2026', $d['compare']['label']);
        $this->assertFalse($d['compare']['same_days']);
        $this->assertTrue($d['window']['can_next']);
        $this->assertTrue($d['window']['can_prev']);
    }

    public function testTheEndDateIsKeptInsideTheData(): void
    {
        $this->stSale('2024-03-10', [['A-1', 1, 100]]);
        $this->assertSame('2026-12-02', $this->build('m', '2030-01-01')['window']['to'], 'A future end is today.');
        $early = $this->build('m', '2020-01-01');
        $this->assertSame('2024-03-01', $early['window']['from'], 'Before the first sale: the earliest window.');
        $this->assertSame('2025-02-28', $early['window']['to']);
        $this->assertFalse($early['window']['can_prev']);
        $this->assertSame(['group' => 'm', 'end' => '', 'supplier' => 'all'], SupplierTrend::params(['group' => 'x', 'end' => '2026-02-30', 'supplier' => '1 OR 1=1']));
        $this->assertSame('SUP-002', SupplierTrend::params(['supplier' => 'SUP-002'])['supplier']);

        $this->stSupplier('SUP-003', 'Archived Co', false, false);
        $this->stSupplier('SUP-004', 'Sample Co', true);
        $this->assertSame('SUP-003', SupplierTrend::params(['supplier' => 'SUP-003'])['supplier'], 'Archived is valid.');
        $this->assertSame('SUP-004', SupplierTrend::params(['supplier' => 'SUP-004'])['supplier'], 'Sample is valid.');
        $this->assertSame('SUP-003', SupplierTrend::params(['supplier' => "  SUP-003\t"])['supplier'], 'Trimmed first.');
        foreach (['SUP-999', '1', "' OR 1=1", '<script>', str_repeat('S', 11), '', '   ', 'sup-003', null, ['SUP-003'], 3] as $bad) {
            $this->assertSame('all', SupplierTrend::params(['supplier' => $bad])['supplier'], var_export($bad, true));
        }
    }

    public function testNewWhenThereWereNoSalesBefore(): void
    {
        $this->stSale('2026-11-03', [['A-1', 1, 100]]);
        $this->stSale('2025-11-03', [['B-1', 1, 100]]);
        $d = $this->build('m');

        $this->assertSame('new', $this->row($d, 'SUP-001')['change']['kind']);
        $this->assertSame('New', SupplierTrend::changeText($this->row($d, 'SUP-001')['change']));
        $this->assertSame('—', SupplierTrend::changeText(SupplierTrend::change(0, 0)));
        $this->assertSame('+12%', SupplierTrend::changeText(SupplierTrend::change(112, 100)));
        $this->assertSame('−4%', SupplierTrend::changeText(SupplierTrend::change(96, 100)));
    }

    // ------------------------------------------------------------------ orders start

    public function testOrdersStartComesFromTheDatabaseAndItsPeriodIsNotShaded(): void
    {
        $this->stSale('2026-11-03', [['A-1', 1, 100]]);
        $none = $this->build('m');
        $this->assertSame('No orders recorded yet', $none['no_orders']);
        $this->assertNotContains(false, $none['shaded'], 'No orders at all: every period is shaded.');

        $this->stOrder('SO-9', 'SUP-001', 'Cancelled', '2026-11-08', null, null, [['A-1', 1, null, 10]]);
        $d = $this->build('m');
        $this->assertSame('2026-11-08', $d['orders_start']);
        $this->assertSame('No orders recorded before Nov 8, 2026', $d['no_orders']);
        $this->assertSame(array_merge(array_fill(0, 10, true), [false, false]), $d['shaded'], 'November (which holds Nov 8) is not shaded.');
        $this->assertSame(9, $d['shade_until']);
    }

    // ------------------------------------------------------------------ colours

    public function testTheTopSixGetFixedColoursAndTheRestAreOtherSuppliers(): void
    {
        foreach (range(3, 8) as $n) {
            $id = sprintf('SUP-%03d', $n);
            $this->stSupplier($id, "Supplier {$n}");
            $this->stItem("I-{$n}", $id);
        }
        // All-time ranking: SUP-003 .. SUP-008 sell more than SUP-001 / SUP-002.
        foreach (range(3, 8) as $n) {
            $this->stSale('2025-06-01', [["I-{$n}", 1, 1000 * (10 - $n)]]);
        }
        $this->stSale('2026-11-03', [['A-1', 1, 50], ['B-1', 1, 40], ['I-8', 1, 5]]);
        $this->stSale('2025-06-03', [['A-1', 1, 60]]);

        $recent = $this->build('m');
        $older  = $this->build('m', '2025-07-31');
        foreach ([$recent, $older] as $d) {
            $this->assertSame(['SUP-003', 'SUP-004', 'SUP-005', 'SUP-006', 'SUP-007', 'SUP-008'], array_keys($d['colours']));
            $this->assertSame(SupplierTrend::PALETTE[5], $d['colours']['SUP-008']);
        }
        $names = array_column($recent['sales_series'], 'name');
        $this->assertSame(['Supplier 8', 'Other suppliers'], $names, 'SUP-001 and SUP-002 are drawn as Other suppliers.');
        $this->assertSame(SupplierTrend::OTHER_COLOR, $this->row($recent, 'SUP-001')['color']);
        $this->assertNotNull($this->row($recent, 'SUP-002'), 'Still their own rows in the table.');
        $this->assertSame('Tactical Gear Inc', $recent['top']['name']);
    }

    public function testTopSupplierTiesGoToTheNameAndNoSalesIsADash(): void
    {
        $this->assertNull($this->build('m')['top']);
        $this->stSale('2026-11-03', [['A-1', 1, 100], ['B-1', 1, 100]]);
        $this->assertSame('Quiapo Patches Co', $this->build('m')['top']['name'], 'Equal sales: name A-Z.');
    }
}
