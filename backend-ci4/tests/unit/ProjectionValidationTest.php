<?php

use App\Libraries\ProjectionValidation as PV;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Projection validation, the pure parts (no database): the holdout years, the hand-checked backtest measures, the
 * Monte Carlo ranges (fixed seed), coverage counting, the sales threshold and the plain-language line.
 *
 * @internal
 */
final class ProjectionValidationTest extends CIUnitTestCase
{
    /** Every day of $from..$to sells $units. */
    private static function days(string $from, string $to, int $units): array
    {
        $out = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $out[$d->format('Y-m-d')] = $units;
        }

        return $out;
    }

    private static function monthly(array $daily): array
    {
        $units = [];
        foreach ($daily as $d => $q) {
            $y = (int) substr($d, 0, 4);
            $m = (int) substr($d, 5, 2);
            $units[$y][$m] = ($units[$y][$m] ?? 0) + $q;
        }

        return $units;
    }

    private static function complete(): Closure
    {
        return static fn (int $y, int $m): bool => $y >= 2021 && $y <= 2025;
    }

    public function testTheHoldoutYearsAreTheLastTwoYearsInsideTheOfficialHistory(): void
    {
        $this->assertSame([2024, 2025], PV::holdoutYears('2026-07-29'));
        $this->assertSame([2024, 2025], PV::holdoutYears('2025-12-31'));
        $this->assertSame([2023, 2024], PV::holdoutYears('2025-12-30'), '2025 is not complete.');
        $this->assertSame([], PV::holdoutYears(null), 'The years are never guessed.');
    }

    public function testTheMeasuresByHand(): void
    {
        $row    = static fn (float $projected, int $actual, int $naive) => ['projected' => $projected, 'actual' => $actual, 'naive' => $naive, 'in80' => true, 'in95' => true, 'inMinMax' => false];
        $result = PV::measures([$row(10.0, 16, 10), $row(20.0, 18, 30), $row(30.0, 26, 25)]);

        $this->assertSame(3, $result['months']);
        $this->assertEqualsWithDelta((6 + 2 + 4) / 3, $result['mae'], 1e-9);
        $this->assertEqualsWithDelta(12 / 60 * 100, $result['wape'], 1e-9);
        $this->assertEqualsWithDelta((6 - 2 - 4) / 3, $result['bias'], 1e-9, 'actual − projected');
        $this->assertEqualsWithDelta((6 + 12 + 1) / 3, $result['naive_mae'], 1e-9);
        $this->assertEqualsWithDelta(19 / 60 * 100, $result['naive_wape'], 1e-9);
        $this->assertTrue($result['beats']);
        $this->assertSame([3, 3, 0], [$result['in80'], $result['in95'], $result['inMinMax']]);
    }

    public function testNothingSoldMeansNoWapeAndNoMonthsMeansNoMeasures(): void
    {
        $zero = ['projected' => 2.0, 'actual' => 0, 'naive' => 2, 'in80' => false, 'in95' => false, 'inMinMax' => false];

        $this->assertNull(PV::measures([$zero])['wape']);
        $this->assertTrue(PV::measures([$zero])['tie']);
        $this->assertNull(PV::measures([]));
    }

    public function testTheSameSeedGivesTheSameRanges(): void
    {
        $daily = [];
        foreach ([2022, 2023, 2024] as $y) {
            $daily["{$y}-03-03"] = 40;
            $daily["{$y}-03-10"] = 7;
            $daily["{$y}-03-21"] = 13;
        }

        $first = PV::simulate($daily, [2024, 2023, 2022], 2025, 3);

        $this->assertSame($first, PV::simulate($daily, [2024, 2023, 2022], 2025, 3));
        $this->assertSame($first, PV::simulate($daily, [2022, 2023, 2024], 2025, 3), 'The order of the base years does not matter.');
        $this->assertLessThanOrEqual($first['low80'], $first['low95']);
        $this->assertGreaterThanOrEqual($first['high80'], $first['high95']);
        $this->assertLessThan($first['high80'], $first['low80']);
        // The expected total is 31 days × 180 units / 93 days = 60.
        $this->assertEqualsWithDelta(60, $first['median'], 15);
    }

    public function testADayWithoutSalesIsAZeroAndNoBaseYearMeansNoRange(): void
    {
        $this->assertSame(['low80' => 0, 'high80' => 0, 'low95' => 0, 'high95' => 0, 'median' => 0], PV::simulate([], [2023], 2024, 1));
        $this->assertNull(PV::simulate([], [], 2024, 1));
    }

    public function testTheSimulatedMonthHasTheTargetMonthsDays(): void
    {
        $daily = self::days('2021-02-01', '2023-02-28', 1);

        $this->assertSame(29, PV::simulate($daily, [2021, 2022, 2023], 2024, 2)['low80'], 'February 2024 has 29 days.');
        $this->assertSame(28, PV::simulate($daily, [2021, 2022, 2023], 2025, 2)['high95']);
    }

    public function testCoverageCountsTheMonthsInsideEachRangeEdgesIncluded(): void
    {
        // One unit every day of 2021-2023, so each range is exactly the number of days in the month.
        $daily = self::days('2021-01-01', '2024-12-31', 1);
        $daily['2024-03-05'] += 9;  // March 2024: 40, above
        $daily['2024-07-05'] -= 1;  // July 2024: 30, below
        $months = PV::holdout(self::monthly($daily), $daily, self::complete(), 2024);
        $result = PV::measures($months);

        $this->assertSame(12, $result['months']);
        $this->assertSame([10, 10], [$result['in80'], $result['in95']], 'A total equal to the edge is inside.');
        $this->assertFalse($months[2]['in80']);
        $this->assertFalse($months[6]['in80']);
        $this->assertSame(9, $result['inMinMax'], 'February 2024 (29) is also outside the 28 of the base years.');
    }

    public function testTheBacktestNeverReadsTheHoldoutYearOrLater(): void
    {
        $daily  = self::days('2021-01-01', '2025-12-31', 1);
        $before = PV::holdout(self::monthly($daily), $daily, self::complete(), 2024);

        foreach (self::days('2024-01-01', '2025-12-31', 500) as $d => $q) {
            $daily[$d] = $q;
        }
        $after = PV::holdout(self::monthly($daily), $daily, self::complete(), 2024);

        foreach (['projected', 'low80', 'high80', 'low95', 'high95', 'min', 'max', 'years'] as $key) {
            $this->assertSame(array_column($before, $key), array_column($after, $key), $key);
        }
        $this->assertSame([2021, 2022, 2023], $after[0]['years']);
    }

    public function testTheThresholdIsAnAverageOf24AYearBeforeEveryHoldout(): void
    {
        $years = static fn (int ...$totals) => array_combine([2021, 2022, 2023, 2024], array_map(static fn ($t) => [1 => $t], $totals));

        $this->assertTrue(PV::enoughSales($years(24, 24, 24, 24), [2024, 2025]));
        $this->assertTrue(PV::enoughSales($years(0, 0, 72, 24), [2024, 2025]), 'An average, not every year.');
        $this->assertFalse(PV::enoughSales($years(24, 24, 23, 100), [2024, 2025]), '2021-2023 average under 24.');
        $this->assertFalse(PV::enoughSales($years(100, 24, 24, 23), [2024, 2025]), '2022-2024 average under 24.');
    }

    public function testTheThresholdAppliesToItemsAndSuppliersOnly(): void
    {
        $daily = [];
        foreach (range(2021, 2025) as $y) {
            foreach (range(1, 12) as $m) {
                $daily[sprintf('%d-%02d-15', $y, $m)] = 1; // 12 a year
            }
        }
        $run = static fn (string $type) => PV::evaluate(self::monthly($daily), $daily, self::complete(), '2025-12-31', ['type' => $type]);

        $this->assertSame('ok', $run('all')['status']);
        $this->assertSame('Too few sales to validate this item.', $run('item')['message']);
        $this->assertSame('Too few sales to validate this supplier.', $run('supplier')['message']);
        $this->assertSame([], $run('supplier')['rows']);
        $this->assertSame("Set 'Official history ends' in Settings to see the validation.", PV::evaluate(self::monthly($daily), $daily, self::complete(), null, ['type' => 'all'])['message']);
    }

    public function testTheLineSaysWhicheverWayItWent(): void
    {
        $all = ['months' => 24, 'wape' => 57.72, 'naive_wape' => 75.83, 'beats' => true, 'tie' => false, 'in80' => 14];

        $this->assertSame(
            'In 2024–2025 the projection beat the “same month last year” benchmark: its WAPE (monthly misses as a share of actual sales) was 57.7% against 75.8%. '
            . 'Actual sales fell inside the 80% range in 14 of 24 months. Demand is lumpy, so use the projection as a planning guide, not an exact figure.',
            PV::line($all, '2024–2025')
        );
        $this->assertStringContainsString('the projection did not beat the', PV::line(['beats' => false] + $all, '2024–2025'));
        $this->assertStringContainsString('the projection did the same as the', PV::line(['beats' => false, 'tie' => true] + $all, '2024–2025'));
    }
}
