<?php

namespace Tests\Unit;

use App\Libraries\SampleSales;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The SAMPLE sales generator's rules (B-median), on made-up official sales (no database): same seed = identical
 * sales, whole quantities, only the days after the official end up to the sample end date, the real weekday
 * pattern (no Sundays when the shop never sold on one), only active sizes with a real main supplier that sold this
 * year, current selling prices, the size's main supplier, no bulk, one receipt per selling day (SS-00001 ...), and
 * the median seasonal index.
 *
 * @internal
 */
final class SampleSalesTest extends CIUnitTestCase
{
    private const END = '2026-07-29';
    private const TO  = '2026-11-30';

    private function suppliers(): array
    {
        return ['SUP-001' => ['is_sample' => false], 'SUP-002' => ['is_sample' => false], 'SMP-001' => ['is_sample' => true]];
    }

    private function products(): array
    {
        $p = [];
        foreach (range(1, 12) as $n) {
            $p[sprintf('I-%03d', $n)] = ['supplier_id' => $n % 2 ? 'SUP-001' : 'SUP-002', 'selling_price' => 100.0 * $n, 'is_active' => true];
        }
        $p['OLD']        = ['supplier_id' => 'SUP-001', 'selling_price' => 50.0, 'is_active' => true];   // not sold this year
        $p['INACTIVE']   = ['supplier_id' => 'SUP-001', 'selling_price' => 50.0, 'is_active' => false];
        $p['SAMPLE-SUP'] = ['supplier_id' => 'SMP-001', 'selling_price' => 50.0, 'is_active' => true];
        $p['NO-SUP']     = ['supplier_id' => null, 'selling_price' => 50.0, 'is_active' => true];
        $p['NO-PRICE']   = ['supplier_id' => 'SUP-001', 'selling_price' => 0.0, 'is_active' => true];

        return $p;
    }

    /**
     * 2023 to the end date, Monday to Saturday only (never a Sunday), a few sizes a day, Novembers busier; a bulk line
     * now and then; sales of the sizes that must be left out.
     */
    private function sales(): array
    {
        mt_srand(11);
        $out = [];
        for ($t = strtotime('2023-01-02 UTC'); $t <= strtotime(self::END . ' UTC'); $t += 86400) {
            $d = gmdate('Y-m-d', $t);
            if (gmdate('N', $t) === '7' || mt_rand(1, 100) > 60) {
                continue;
            }
            $lines = gmdate('m', $t) === '11' ? 4 : 2;
            for ($k = 0; $k < $lines; $k++) {
                $out[] = ['date' => $d, 'item_id' => sprintf('I-%03d', mt_rand(1, 12)), 'qty' => mt_rand(1, 2), 'bulk' => mt_rand(1, 200) === 1];
            }
        }
        $out[] = ['date' => '2024-03-04', 'item_id' => 'OLD', 'qty' => 3, 'bulk' => false];
        foreach (['INACTIVE', 'SAMPLE-SUP', 'NO-SUP', 'NO-PRICE', 'GONE'] as $id) {
            $out[] = ['date' => '2026-03-03', 'item_id' => $id, 'qty' => 2, 'bulk' => false];
        }
        $out[] = ['date' => '2026-07-29', 'item_id' => 'I-001', 'qty' => 500, 'bulk' => true]; // bulk: never a rate

        return $out;
    }

    private function plan(int $seed = SampleSales::SEED): array
    {
        return SampleSales::plan($this->sales(), $this->products(), $this->suppliers(), self::END, self::TO, $seed);
    }

    public function testTheSameSeedGivesIdenticalSalesAndAnotherSeedDoesNot(): void
    {
        $a = $this->plan();
        $this->assertSame($a, $this->plan(), 'Run again: identical.');
        $this->assertNotSame($a['sales'], $this->plan(99)['sales'], 'The seed decides the days and the rounding.');
    }

    public function testOnlyDaysAfterTheEndUpToTheSampleEndDateWithWholeQuantitiesAndNoSundays(): void
    {
        $plan = $this->plan();
        $this->assertNotEmpty($plan['sales']);
        $prev = '';
        foreach ($plan['sales'] as $i => $s) {
            $this->assertSame(sprintf('SS-%05d', $i + 1), $s['receipt_no']);
            $this->assertGreaterThan(self::END, $s['date']);
            $this->assertLessThanOrEqual(self::TO, $s['date']);
            $this->assertGreaterThan($prev, $s['date'], 'One receipt per selling day, in date order.');
            $prev = $s['date'];
            $this->assertNotSame('7', gmdate('N', strtotime($s['date'] . ' UTC')), 'The shop never sold on a Sunday.');
            $this->assertNotEmpty($s['lines']);
            foreach ($s['lines'] as $l) {
                $this->assertIsInt($l['quantity']);
                $this->assertGreaterThan(0, $l['quantity']);
            }
        }
    }

    public function testOnlyActiveSizesWithARealSupplierSoldThisYearAtTheirCurrentPriceAndSupplier(): void
    {
        $plan = $this->plan();
        $p    = $this->products();
        foreach ($plan['sales'] as $s) {
            foreach ($s['lines'] as $l) {
                $this->assertMatchesRegularExpression('/^I-0\d\d$/', $l['item_id'], 'Never a left-out size.');
                $this->assertSame($p[$l['item_id']]['supplier_id'], $l['supplier_id'], 'The size\'s main supplier, never a sample one.');
                $this->assertSame(number_format($p[$l['item_id']]['selling_price'], 2, '.', ''), $l['selling_price'], 'Current selling price.');
            }
        }
        foreach (['inactive' => 'INACTIVE', 'sample_supplier' => 'SAMPLE-SUP', 'no_supplier' => 'NO-SUP', 'no_price' => 'NO-PRICE', 'unknown_item' => 'GONE'] as $reason => $id) {
            $this->assertSame([$id], $plan['skipped'][$reason]['items'], $reason);
        }
        $this->assertSame(12, $plan['sizes'], 'OLD was not sold this year: it does not continue.');
    }

    public function testMonthlyTotalsFollowTheRateAndTheMedianSeasonalIndex(): void
    {
        $plan  = $this->plan();
        $sales = $this->sales();
        // The rate: non-bulk units of the 12 sizes, Jan 1 - Jul 29 (210 days).
        $units = 0;
        foreach ($sales as $s) {
            if (! $s['bulk'] && $s['date'] >= '2026-01-01' && str_starts_with($s['item_id'], 'I-')) {
                $units += $s['qty'];
            }
        }
        $rate = $units / 210;
        $byMonth = [];
        foreach ($plan['sales'] as $s) {
            foreach ($s['lines'] as $l) {
                $byMonth[substr($s['date'], 0, 7)] = ($byMonth[substr($s['date'], 0, 7)] ?? 0) + $l['quantity'];
            }
        }
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11'], array_keys($plan['index']));
        $this->assertGreaterThan($plan['index']['2026-10'], $plan['index']['2026-11'], 'November was busier every year.');
        foreach (['2026-08' => 31, '2026-09' => 30, '2026-10' => 31, '2026-11' => 30] as $ym => $days) {
            $expected = $rate * $days * $plan['index'][$ym];
            // Each of the 12 sizes is rounded up or down on its own: at most 12 units off the expected total.
            $this->assertEqualsWithDelta($expected, $byMonth[$ym] ?? 0, 12, $ym);
        }
    }

    public function testAsSalesLinesFeedsThePurchasePlanAsSampleNonBulkLines(): void
    {
        $lines = SampleSales::asSalesLines($this->plan());
        $this->assertNotEmpty($lines);
        foreach ($lines as $l) {
            $this->assertTrue($l['sample']);
            $this->assertFalse($l['bulk']);
        }
    }
}
