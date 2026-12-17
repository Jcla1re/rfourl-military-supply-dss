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
        $this->assertSame(['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''], DashboardStats::vsLastMonth(0, 530, 'Nov 1–13'));
        $this->assertSame(['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''], DashboardStats::vsLastMonth(0, 0, 'Nov 1–13'));
    }

    public function testThisMonthWhenLastMonthHadNoSales(): void
    {
        $this->assertSame(['tone' => 'same', 'text' => '—', 'note' => 'vs ₱0 · Nov 1–13'], DashboardStats::vsLastMonth(500, 0, 'Nov 1–13'));
    }

    public function testThisMonthEqualToLastMonth(): void
    {
        $this->assertSame(['tone' => 'same', 'text' => 'Same as last month', 'note' => ''], DashboardStats::vsLastMonth(530, 530, 'Nov 1–13'));
    }

    public function testThisMonthUpAndDown(): void
    {
        $this->assertSame(['tone' => 'up', 'text' => '▲ 50%', 'note' => 'vs ₱600 · Nov 1–13'], DashboardStats::vsLastMonth(900, 600, 'Nov 1–13'));
        $this->assertSame(['tone' => 'down', 'text' => '▼ 40%', 'note' => 'vs ₱1,500 · Nov 1–13'], DashboardStats::vsLastMonth(900, 1500, 'Nov 1–13'));
        $this->assertSame(['tone' => 'up', 'text' => '▲ <1%', 'note' => 'vs ₱1,000 · Nov 1–13'], DashboardStats::vsLastMonth(1001, 1000, 'Nov 1–13'), 'Never a misleading 0%.');
    }

    public function testThereIsNoSalesTodayPill(): void
    {
        $this->assertFalse(method_exists(DashboardStats::class, 'vsYesterday'), 'Sales Today is a number only.');
    }

    public function testTheMonthWindowIsCutToTheEndOfAShorterMonth(): void
    {
        $this->assertSame(
            ['from' => '2027-03-01', 'to' => '2027-03-31', 'prev_from' => '2027-02-01', 'prev_to' => '2027-02-28', 'prev_label' => 'Feb 1–28', 'label' => 'Mar 1–31 vs Feb 1–28'],
            DashboardStats::monthToDate('2027-03-31')
        );
        $this->assertSame(
            ['from' => '2027-03-01', 'to' => '2027-03-13', 'prev_from' => '2027-02-01', 'prev_to' => '2027-02-13', 'prev_label' => 'Feb 1–13', 'label' => 'Mar 1–13 vs Feb 1–13'],
            DashboardStats::monthToDate('2027-03-13')
        );
        $this->assertSame('2028-02-29', DashboardStats::monthToDate('2028-03-31')['prev_to'], 'Leap year.');
        $this->assertSame(['2026-11-01', '2026-11-30'], array_values(array_intersect_key(DashboardStats::monthToDate('2026-12-31'), ['prev_from' => 1, 'prev_to' => 1])));
        $this->assertSame(['2025-12-01', '2025-12-13'], [DashboardStats::monthToDate('2026-01-13')['prev_from'], DashboardStats::monthToDate('2026-01-13')['prev_to']], 'January looks back to last December.');
        $this->assertSame('Dec 1 vs Nov 1', DashboardStats::monthToDate('2026-12-01')['label']);
        $this->assertSame('Nov 1', DashboardStats::monthToDate('2026-12-01')['prev_label'], 'A single day on the 1st.');
    }

    public function testTheComparisonTextNamesLastMonthsDates(): void
    {
        $note = static fn (string $today, float $now, float $before) => DashboardStats::vsLastMonth($now, $before, DashboardStats::monthToDate($today)['prev_label'])['note'];

        $this->assertSame('vs ₱112,000 · Nov 1–13', $note('2026-12-13', 125430, 112000));
        $this->assertSame('vs ₱600 · Feb 1–28', $note('2027-03-31', 900, 600), 'Cut to the end of the shorter month.');
        $this->assertSame('vs ₱600 · Nov 1', $note('2026-12-01', 900, 600), 'A single day on the 1st.');
        $this->assertSame('vs ₱0 · Nov 1–13', $note('2026-12-13', 500, 0), 'No sales last month still names the dates.');
    }

    public function testTheTooltipDatesMatchTheRollingWeeks(): void
    {
        $dates = DashboardStats::rollingWeekDates('2026-12-13');

        $this->assertSame(['Mon, Dec 7', 'Tue, Dec 8', 'Wed, Dec 9', 'Thu, Dec 10', 'Fri, Dec 11', 'Sat, Dec 12', 'Sun, Dec 13'], $dates['current']);
        $this->assertSame('Wed, Dec 2', $dates['previous'][2], 'Each line shows its own date.');
        $this->assertSame('Mon, Nov 30', $dates['previous'][0]);
        $this->assertSame(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], $dates['weekdays'], 'Tooltip titles.');
    }

    public function testTheRangeLabel(): void
    {
        $this->assertSame('Dec 12–18', DashboardStats::rangeLabel('2026-12-12', '2026-12-18'), 'Same month: en dash, no spaces.');
        $this->assertSame('Nov 27 – Dec 3', DashboardStats::rangeLabel('2026-11-27', '2026-12-03'), 'Across two months: spaced en dash.');
        $this->assertSame('Dec 29 – Jan 4', DashboardStats::rangeLabel('2026-12-29', '2027-01-04'), 'Across a year: no year shown.');
    }

    public function testTheLegendRangesAreTheChartsTwoWindows(): void
    {
        $same = DashboardStats::rollingWeekDates('2026-12-18');
        $this->assertSame('Dec 12–18', $same['current_range']);
        $this->assertSame('Dec 5–11', $same['previous_range']);

        $cross = DashboardStats::rollingWeekDates('2026-12-03');
        $this->assertSame('Nov 27 – Dec 3', $cross['current_range']);
        $this->assertSame('Nov 20–26', $cross['previous_range']);

        // Each range starts and ends on the first and last tooltip date of its window.
        foreach (['2026-12-18', '2026-12-03', '2027-01-04'] as $today) {
            $d = DashboardStats::rollingWeekDates($today);
            foreach (['current', 'previous'] as $w) {
                $first = new \DateTimeImmutable(substr($d[$w][0], 5) . ' 2026');
                $this->assertStringStartsWith($first->format('M j'), $d[$w . '_range'], "{$today} {$w}");
                $this->assertStringEndsWith(substr($d[$w][6], strrpos($d[$w][6], ' ') + 1), $d[$w . '_range'], "{$today} {$w}");
            }
        }
        $this->assertSame('Dec 29 – Jan 4', DashboardStats::rollingWeekDates('2027-01-04')['current_range']);
    }

    public function testThisMonthTextsAreUnchangedByTheRangeLabel(): void
    {
        $this->assertSame('Dec 1–13 vs Nov 1–13', DashboardStats::monthToDate('2026-12-13')['label'], 'The This Month tooltip.');
        $this->assertSame('vs ₱112,000 · Nov 1–13', DashboardStats::vsLastMonth(125430, 112000, DashboardStats::monthToDate('2026-12-13')['prev_label'])['note']);
        $this->assertSame('Dec 1 vs Nov 1', DashboardStats::monthToDate('2026-12-01')['label']);
    }
}
