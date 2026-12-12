<?php

use App\Libraries\DashboardStats;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The Owner dashboard's comparison rules: the This Month pill and its window
 * (same days last month, cut to the end of a shorter month), and the chart's tooltip dates.
 *
 * @internal
 */
final class DashboardStatsTest extends CIUnitTestCase
{
    public function testThisMonthWithNoSalesYetIsNeverMinusOneHundredPercent(): void
    {
        $this->assertSame(['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''], DashboardStats::vsLastMonth(0, 530));
        $this->assertSame(['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''], DashboardStats::vsLastMonth(0, 0));
    }

    public function testThisMonthWhenLastMonthHadNoSales(): void
    {
        $this->assertSame(['tone' => 'same', 'text' => '—', 'note' => 'No sales same days last month'], DashboardStats::vsLastMonth(500, 0));
    }

    public function testThisMonthEqualToLastMonth(): void
    {
        $this->assertSame(['tone' => 'same', 'text' => 'Same as last month', 'note' => ''], DashboardStats::vsLastMonth(530, 530));
    }

    public function testThisMonthUpAndDown(): void
    {
        $this->assertSame(['tone' => 'up', 'text' => '▲ 50%', 'note' => 'vs ₱600 same days last month'], DashboardStats::vsLastMonth(900, 600));
        $this->assertSame(['tone' => 'down', 'text' => '▼ 40%', 'note' => 'vs ₱1,500 same days last month'], DashboardStats::vsLastMonth(900, 1500));
        $this->assertSame(['tone' => 'up', 'text' => '▲ <1%', 'note' => 'vs ₱1,000 same days last month'], DashboardStats::vsLastMonth(1001, 1000), 'Never a misleading 0%.');
    }

    public function testThereIsNoSalesTodayPill(): void
    {
        $this->assertFalse(method_exists(DashboardStats::class, 'vsYesterday'), 'Sales Today is a number only.');
    }

    public function testTheMonthWindowIsCutToTheEndOfAShorterMonth(): void
    {
        $this->assertSame(
            ['from' => '2027-03-01', 'to' => '2027-03-31', 'prev_from' => '2027-02-01', 'prev_to' => '2027-02-28', 'label' => 'Mar 1–31 vs Feb 1–28'],
            DashboardStats::monthToDate('2027-03-31')
        );
        $this->assertSame(
            ['from' => '2027-03-01', 'to' => '2027-03-13', 'prev_from' => '2027-02-01', 'prev_to' => '2027-02-13', 'label' => 'Mar 1–13 vs Feb 1–13'],
            DashboardStats::monthToDate('2027-03-13')
        );
        $this->assertSame('2028-02-29', DashboardStats::monthToDate('2028-03-31')['prev_to'], 'Leap year.');
        $this->assertSame(['2026-11-01', '2026-11-30'], array_values(array_intersect_key(DashboardStats::monthToDate('2026-12-31'), ['prev_from' => 1, 'prev_to' => 1])));
        $this->assertSame(['2025-12-01', '2025-12-13'], [DashboardStats::monthToDate('2026-01-13')['prev_from'], DashboardStats::monthToDate('2026-01-13')['prev_to']], 'January looks back to last December.');
        $this->assertSame('Dec 1 vs Nov 1', DashboardStats::monthToDate('2026-12-01')['label']);
    }

    public function testTheTooltipDatesMatchTheRollingWeeks(): void
    {
        $dates = DashboardStats::rollingWeekDates('2026-12-13');

        $this->assertSame(['Mon, Dec 7', 'Tue, Dec 8', 'Wed, Dec 9', 'Thu, Dec 10', 'Fri, Dec 11', 'Sat, Dec 12', 'Sun, Dec 13'], $dates['current']);
        $this->assertSame('Wed, Dec 2', $dates['previous'][2], 'Each line shows its own date.');
        $this->assertSame('Mon, Nov 30', $dates['previous'][0]);
    }
}
