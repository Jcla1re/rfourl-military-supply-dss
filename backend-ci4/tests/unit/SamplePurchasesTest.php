<?php

namespace Tests\Unit;

use App\Libraries\SamplePurchases;
use App\Libraries\SampleSales;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The SAMPLE purchase generator's rules, on made-up sales (no database): same seed = identical rows, stock never
 * below zero before a sale, nothing after the end date, the owner's rule (20 when on hand + on order <= 2), the
 * opening lot, the safety net, bulk orders, receipts, and the sizes it must leave out (sample supplier, no
 * supplier, no unit cost).
 *
 * @internal
 */
final class SamplePurchasesTest extends CIUnitTestCase
{
    private const END = '2026-07-29';
    private const TO  = '2026-11-30';

    /** Suppliers: two real ones (7 and 14 days), one sample supplier. */
    private function suppliers(): array
    {
        return [
            'SUP-001' => ['lead_time_days' => 7, 'is_sample' => false],
            'SUP-002' => ['lead_time_days' => 14, 'is_sample' => false],
            'SMP-001' => ['lead_time_days' => 3, 'is_sample' => true],
        ];
    }

    private function products(): array
    {
        $p = [];
        foreach (range(1, 40) as $n) {
            $p[sprintf('I-%03d', $n)] = ['supplier_id' => $n % 2 ? 'SUP-001' : 'SUP-002', 'supplier_min_qty' => $n === 7 ? 30 : null, 'unit_cost' => 10.0 + $n];
        }
        $p['SAMPLE-SUP'] = ['supplier_id' => 'SMP-001', 'supplier_min_qty' => null, 'unit_cost' => 50.0];
        $p['NO-SUP']     = ['supplier_id' => null, 'supplier_min_qty' => null, 'unit_cost' => 50.0];
        $p['NO-COST']    = ['supplier_id' => 'SUP-001', 'supplier_min_qty' => null, 'unit_cost' => 0.0];

        return $p;
    }

    /** About five years of made-up sales: fast and slow sizes, big lines, bulk lines, a few after the end date. */
    private function sales(int $seed = 7): array
    {
        mt_srand($seed);
        $out = [];
        $day = strtotime('2021-02-01 UTC');
        while ($day <= strtotime('2026-09-30 UTC')) {
            $date = gmdate('Y-m-d', $day);
            foreach (range(1, mt_rand(0, 4)) as $_) {
                $n     = mt_rand(1, 100) <= 70 ? mt_rand(1, 6) : mt_rand(7, 40); // a few fast sizes, many slow ones
                $qty   = mt_rand(1, 100) <= 3 ? mt_rand(25, 120) : mt_rand(1, 3);
                $out[] = ['date' => $date, 'item_id' => sprintf('I-%03d', $n), 'qty' => $qty, 'bulk' => mt_rand(1, 100) === 1];
            }
            $day += 86400 * mt_rand(1, 3);
        }
        foreach (['SAMPLE-SUP', 'NO-SUP', 'NO-COST', 'GONE'] as $id) {
            $out[] = ['date' => '2024-05-05', 'item_id' => $id, 'qty' => 2, 'bulk' => false];
        }

        return $out;
    }

    private function plan(int $seed = SamplePurchases::SEED, ?array $sales = null, string $end = self::END): array
    {
        return SamplePurchases::plan($sales ?? $this->sales(), $this->products(), $this->suppliers(), 20, $end, $seed);
    }

    /** @return list<array> every line with its receipt's dates and supplier */
    private function lines(array $plan): array
    {
        $out = [];
        foreach ($plan['receipts'] as $r) {
            foreach ($r['lines'] as $l) {
                $out[] = $l + ['supplier_id' => $r['supplier_id'], 'order_date' => $r['order_date'], 'arrival_date' => $r['arrival_date'], 'receipt_no' => $r['receipt_no']];
            }
        }

        return $out;
    }

    public function testTheSameSeedGivesIdenticalRowsAndAnotherSeedDoesNot(): void
    {
        $a = $this->plan();
        $this->assertSame($a, $this->plan(), 'Run again: identical.');
        $this->assertSame($a, SamplePurchases::plan(array_reverse(array_reverse($this->sales())), $this->products(), $this->suppliers(), 20, self::END), 'Same input, same output.');
        $this->assertNotSame($a['receipts'], $this->plan(99)['receipts'], 'The seed decides late deliveries and payment.');
        $this->assertGreaterThan(50, count($a['receipts']));
    }

    public function testStockNeverGoesBelowZeroBeforeAnySale(): void
    {
        foreach ([7, 11, 2026] as $dataSeed) {
            $sales = $this->sales($dataSeed);
            $plan  = $this->plan(SamplePurchases::SEED, $sales);
            $in    = [];
            $bulk  = [];
            foreach ($this->lines($plan) as $l) {
                if ($l['kind'] === 'bulk') {
                    $bulk[$l['item_id']][] = $l;
                } else {
                    $in[$l['item_id']][$l['arrival_date']] = ($in[$l['item_id']][$l['arrival_date']] ?? 0) + $l['quantity'];
                }
            }
            $byItem = [];
            foreach ($sales as $s) {
                if ($s['date'] <= self::END && str_starts_with($s['item_id'], 'I-')) {
                    $byItem[$s['item_id']][] = $s;
                }
            }
            $checked = 0;
            foreach ($byItem as $id => $list) {
                $onHand  = 0;
                $arrived = [];
                foreach ($list as $s) {
                    foreach ($in[$id] ?? [] as $date => $qty) {
                        if ($date <= $s['date'] && ! isset($arrived[$date])) {
                            $onHand += $qty;
                            $arrived[$date] = true;
                        }
                    }
                    if ($s['bulk']) {
                        // Ordered for the customer: a purchase of exactly that qty arrived before the sale.
                        $match = array_filter($bulk[$id] ?? [], static fn ($b) => $b['quantity'] === $s['qty'] && $b['arrival_date'] <= $s['date']);
                        $this->assertNotEmpty($match, "{$id}: bulk sale on {$s['date']} has its own purchase");

                        continue;
                    }
                    $onHand -= $s['qty'];
                    $this->assertGreaterThanOrEqual(0, $onHand, "{$id}: stock below zero after the sale on {$s['date']} (data seed {$dataSeed})");
                    $checked++;
                }
            }
            $this->assertGreaterThan(300, $checked);
        }
    }

    public function testNothingAfterTheEndDateAndNothingWithoutASale(): void
    {
        $plan = $this->plan();
        foreach ($this->lines($plan) as $l) {
            $this->assertLessThanOrEqual(self::END, $l['arrival_date']);
            $this->assertLessThanOrEqual($l['arrival_date'], $l['order_date']);
        }
        $this->assertSame([], $this->plan(SamplePurchases::SEED, [])['receipts'], 'No sales, no purchases.');
        // An earlier end date: only sales up to it are used.
        foreach ($this->lines($this->plan(SamplePurchases::SEED, null, '2023-12-31')) as $l) {
            $this->assertLessThanOrEqual('2023-12-31', $l['arrival_date']);
        }
    }

    public function testNeverASampleSupplierAndSizesWithoutSupplierOrCostAreLeftOutAndListed(): void
    {
        $plan  = $this->plan();
        $items = array_unique(array_column($this->lines($plan), 'item_id'));
        $this->assertSame([], array_values(array_intersect($items, ['SAMPLE-SUP', 'NO-SUP', 'NO-COST', 'GONE'])));
        foreach ($plan['receipts'] as $r) {
            $this->assertContains($r['supplier_id'], ['SUP-001', 'SUP-002'], 'Never a sample supplier.');
            foreach ($r['lines'] as $l) {
                $this->assertGreaterThan(0, (float) $l['unit_price'], 'Never a ₱0 line.');
            }
        }
        $this->assertSame(['sizes' => 1, 'units' => 2, 'items' => ['SAMPLE-SUP']], $plan['skipped']['sample_supplier']);
        $this->assertSame(['sizes' => 1, 'units' => 2, 'items' => ['NO-SUP']], $plan['skipped']['no_supplier']);
        $this->assertSame(['sizes' => 1, 'units' => 2, 'items' => ['NO-COST']], $plan['skipped']['no_cost']);
        $this->assertSame(['sizes' => 1, 'units' => 2, 'items' => ['GONE']], $plan['skipped']['unknown_item']);
    }

    public function testOpeningLotIsTheFirstYearsSalesBetweenOneAndTwentyArrivingSevenDaysBefore(): void
    {
        $s = static fn ($d, $q, $bulk = false) => ['date' => $d, 'item_id' => 'I-001', 'qty' => $q, 'bulk' => $bulk];
        $plan = $this->plan(SamplePurchases::SEED, [$s('2022-03-10', 1), $s('2022-09-01', 2), $s('2023-03-10', 5)]);
        $open = array_values(array_filter($this->lines($plan), static fn ($l) => $l['kind'] === 'opening'));
        $this->assertCount(1, $open);
        $this->assertSame(3, $open[0]['quantity'], 'Units sold in the 365 days from the first sale (the 2023-03-10 sale is outside).');
        $this->assertSame('2022-03-03', $open[0]['arrival_date']);
        $this->assertSame('2022-02-24', $open[0]['order_date'], 'Ordered the supplier delivery time (7 days) earlier.');
        $this->assertSame('11.00', $open[0]['unit_price'], 'The current unit cost.');

        $big = $this->plan(SamplePurchases::SEED, [$s('2022-03-10', 3), $s('2022-04-10', 50)]);
        $this->assertSame(20, array_values(array_filter($this->lines($big), static fn ($l) => $l['kind'] === 'opening'))[0]['quantity'], 'At most 20.');

        $bulkOnly = $this->plan(SamplePurchases::SEED, [$s('2022-03-10', 40, true)]);
        $this->assertSame(['bulk'], array_column($this->lines($bulkOnly), 'kind'), 'A size sold only in bulk gets only its bulk purchase.');
    }

    public function testTheOwnerRuleOrdersTwentyWhenStockFallsToTwoUnlessNoSaleInTheNextYear(): void
    {
        $s = static fn ($d, $q) => ['date' => $d, 'item_id' => 'I-001', 'qty' => $q, 'bulk' => false];
        // First year: 20 sold -> opening 20. Falls to 2 on 2022-06-01 -> order 20 that day.
        $sales = [$s('2022-01-10', 10), $s('2022-06-01', 8), $s('2022-12-01', 2), $s('2023-05-01', 1)];
        $lines = $this->lines($this->plan(SamplePurchases::SEED, $sales));
        $restock = array_values(array_filter($lines, static fn ($l) => $l['kind'] === 'restock'));
        $this->assertNotEmpty($restock);
        $this->assertSame('2022-06-01', $restock[0]['order_date']);
        $this->assertSame(20, $restock[0]['quantity']);
        $lead = (strtotime($restock[0]['arrival_date']) - strtotime($restock[0]['order_date'])) / 86400;
        $this->assertTrue($lead === 7.0 || ($lead >= 14 && $lead <= 28), "Normal 7 days, or late 14-28 days (got {$lead}).");

        // The supplier minimum is used when higher (I-007: 30).
        $seven = $this->lines($this->plan(SamplePurchases::SEED, array_map(static fn ($x) => ['item_id' => 'I-007'] + $x, $sales)));
        $this->assertSame(30, array_values(array_filter($seven, static fn ($l) => $l['kind'] === 'restock'))[0]['quantity']);

        // No sale within 365 days after stock falls to 2: no restock.
        $dead = $this->lines($this->plan(SamplePurchases::SEED, [$s('2022-01-10', 3), $s('2024-01-10', 1)]));
        $this->assertSame([], array_values(array_filter($dead, static fn ($l) => $l['kind'] === 'restock' && $l['order_date'] === '2022-01-10')));
    }

    public function testSafetyNetAndBulkArriveThreeDaysBeforeTheSale(): void
    {
        $s = static fn ($d, $q, $bulk = false) => ['date' => $d, 'item_id' => 'I-001', 'qty' => $q, 'bulk' => $bulk];
        $lines = $this->lines($this->plan(SamplePurchases::SEED, [$s('2022-01-10', 1), $s('2022-01-20', 45), $s('2022-02-01', 37, true)]));
        $safety = array_values(array_filter($lines, static fn ($l) => $l['kind'] === 'safety'));
        $this->assertCount(1, $safety);
        $this->assertSame('2022-01-17', $safety[0]['arrival_date']);
        // Opening 20 (first-year sales 46, capped), 19 left after the first sale: shortfall 26, rounded up to 40.
        $this->assertSame(40, $safety[0]['quantity'], 'Shortfall rounded up to a multiple of 20.');
        $bulk = array_values(array_filter($lines, static fn ($l) => $l['kind'] === 'bulk'));
        $this->assertSame([['2022-01-29', 37]], [[$bulk[0]['arrival_date'], $bulk[0]['quantity']]], 'Exactly the bulk qty, 3 days before.');
    }

    public function testReceiptsAreOnePerSupplierOrderDateAndArrivalWithCashOrCheck(): void
    {
        $plan = $this->plan();
        $keys = [];
        $pay  = [];
        foreach ($plan['receipts'] as $i => $r) {
            $k = $r['supplier_id'] . '|' . $r['order_date'] . '|' . $r['arrival_date'];
            $this->assertArrayNotHasKey($k, $keys);
            $keys[$k] = true;
            $this->assertSame(sprintf('SPR-%05d', $i + 1), $r['receipt_no']);
            $this->assertContains($r['payment_method'], ['Cash', 'Check']);
            $pay[$r['payment_method']] = ($pay[$r['payment_method']] ?? 0) + 1;
            $item = array_map(static fn ($l) => $l['item_id'] . '|' . $l['kind'], $r['lines']);
            $this->assertSame(count($item), count(array_unique($item)), 'One line per item and kind on a receipt.');
            $normal = $this->suppliers()[$r['supplier_id']]['lead_time_days'];
            $this->assertSame((strtotime($r['arrival_date']) - strtotime($r['order_date'])) / 86400 > $normal ? 1 : 0, $r['is_late']);
        }
        $this->assertCount(2, $pay);
        $this->assertEqualsWithDelta(0.5, $pay['Cash'] / count($plan['receipts']), 0.12, 'About half cash.');
        $late = array_filter($plan['receipts'], static fn ($r) => $r['is_late'] === 1);
        $this->assertNotEmpty($late, 'Some restock orders arrive late.');
    }

    public function testTheEndIsTheSettingAndTheSampleEndDateIsCheckedThenRefusedOtherwise(): void
    {
        $today = '2026-12-06';
        $this->assertSame(['end' => '2026-07-29', 'to' => '2026-11-30', 'error' => null], SamplePurchases::endDate('2026-07-29', null, null, $today), 'Default: Nov 30, 2026.');
        $this->assertSame(SampleSales::DEFAULT_TO, SamplePurchases::endDate('2026-07-29', null, '', $today)['to']);
        $this->assertSame(['end' => '2026-07-29', 'to' => '2026-10-31', 'error' => null], SamplePurchases::endDate('2026-07-29', null, '2026-10-31', $today), '--sample-to.');
        $this->assertSame('2026-11-30', SamplePurchases::endDate('2026-07-29', '2026-12-01', null, $today)['to'], 'Before Real use starts: fine.');
        $this->assertStringContainsString("'Official history ends'", SamplePurchases::endDate(null, null, null, $today)['error'], 'No setting: refused (no --until any more).');
        $this->assertStringContainsString('must be after', SamplePurchases::endDate('2026-07-29', null, '2026-07-29', $today)['error']);
        $this->assertStringContainsString('future', SamplePurchases::endDate('2026-07-29', null, '2026-12-07', $today)['error']);
        $this->assertStringContainsString("'Real use starts'", SamplePurchases::endDate('2026-07-29', '2026-11-30', null, $today)['error'], 'Never overlapping real use.');
        foreach (['2026-02-30', 'yesterday', '2026/07/29'] as $bad) {
            $this->assertStringContainsString('must be a date', SamplePurchases::endDate('2026-07-29', null, $bad, $today)['error'], $bad);
        }
    }

    // ------------------------------------------------------------------ version 2: continued by the sample sales

    /** Made-up sample sales after the end: a few sizes most days, one size only sold in the sample period. */
    private function sampleSales(string $to = self::TO): array
    {
        $out = [];
        for ($d = '2026-07-30', $n = 0; $d <= $to; $d = gmdate('Y-m-d', strtotime($d . ' UTC') + 86400), $n++) {
            foreach ([1, 2, 3, 8, 15] as $k => $i) {
                if (($n + $k) % ($i < 4 ? 1 : 6) === 0) {
                    $out[] = ['date' => $d, 'item_id' => sprintf('I-%03d', $i), 'qty' => 1 + ($n + $k) % 3, 'bulk' => false, 'sample' => true];
                }
            }
            if ($n % 9 === 4) {
                $out[] = ['date' => $d, 'item_id' => 'I-040', 'qty' => 2, 'bulk' => false, 'sample' => true]; // unsold before the end
            }
        }

        return $out;
    }

    /** The official sales only (up to the end), without I-040, so it is first sold in the sample period. */
    private function official(): array
    {
        return array_values(array_filter($this->sales(), static fn ($s) => $s['date'] <= self::END && $s['item_id'] !== 'I-040'));
    }

    public function testTheHistoryUpToTheOfficialEndIsExactlyAsWithoutSampleSales(): void
    {
        $v1 = SamplePurchases::plan($this->official(), $this->products(), $this->suppliers(), 20, self::END);
        $v2 = SamplePurchases::plan(array_merge($this->official(), $this->sampleSales()), $this->products(), $this->suppliers(), 20, self::END, SamplePurchases::SEED, self::TO);

        $upToEnd = array_values(array_filter($v2['receipts'], static fn ($r) => $r['arrival_date'] <= self::END));
        $this->assertSame($v1['receipts'], $upToEnd, 'Same receipts, numbers, lines, units, prices, payment and late flags up to the official end.');
        $this->assertSame($v1['receipts'], array_values(array_filter($v2['receipts'], static fn ($r) => $r['order_date'] <= self::END)), 'Nothing new is ORDERED on or before the end either.');
        $after = array_values(array_filter($v2['receipts'], static fn ($r) => $r['arrival_date'] > self::END));
        $this->assertNotEmpty($after, 'The sample sales get purchases after the end.');
        foreach ($this->lines(['receipts' => $after]) as $l) {
            $this->assertGreaterThan(self::END, $l['order_date'], 'Decided after the end.');
            $this->assertLessThanOrEqual(self::TO, $l['arrival_date'], 'Never after the sample end date.');
            $this->assertGreaterThanOrEqual($l['order_date'], $l['arrival_date']);
            $this->assertNotSame('bulk', $l['kind'], 'Sample sales have no bulk lines.');
        }
        $this->assertSame('2026-07-29', $v2['end']);
        $this->assertSame(self::TO, $v2['to']);
    }

    public function testAfterTheEndStockStillNeverGoesBelowZeroAndTheOwnerRuleCarriesOn(): void
    {
        $sales = array_merge($this->official(), $this->sampleSales());
        $plan  = SamplePurchases::plan($sales, $this->products(), $this->suppliers(), 20, self::END, SamplePurchases::SEED, self::TO);
        $in = [];
        foreach ($this->lines($plan) as $l) {
            if ($l['kind'] !== 'bulk') {
                $in[$l['item_id']][$l['arrival_date']] = ($in[$l['item_id']][$l['arrival_date']] ?? 0) + $l['quantity'];
            }
        }
        $out = [];
        foreach ($sales as $s) {
            if (! $s['bulk'] && isset($in[$s['item_id']])) {
                $out[$s['item_id']][$s['date']] = ($out[$s['item_id']][$s['date']] ?? 0) + $s['qty'];
            }
        }
        foreach ($out as $id => $days) {
            $dates = array_unique(array_merge(array_keys($days), array_keys($in[$id])));
            sort($dates);
            $stock = 0;
            foreach ($dates as $d) {
                $stock += ($in[$id][$d] ?? 0) - ($days[$d] ?? 0);
                $this->assertGreaterThanOrEqual(0, $stock, "{$id} on {$d}");
            }
        }
        $kinds = array_count_values(array_column(array_filter($this->lines($plan), static fn ($l) => $l['arrival_date'] > self::END), 'kind'));
        $this->assertArrayHasKey('restock', $kinds, 'The owner rule keeps ordering after the end.');
        // I-040 is first sold in the sample period: its opening lot is decided after the end too.
        $open = array_values(array_filter($this->lines($plan), static fn ($l) => $l['item_id'] === 'I-040' && $l['kind'] === 'opening'));
        $this->assertCount(1, $open);
        $this->assertGreaterThan(self::END, $open[0]['order_date']);
    }

    public function testAPurchaseDrivenByASampleSaleIsNeverDatedOnOrBeforeTheEnd(): void
    {
        // Ordered Jul 30 at the earliest, never arriving before it is ordered; dates after the end are kept.
        $this->assertSame(['2026-07-30', '2026-08-04'], SamplePurchases::afterEnd('2026-07-28', '2026-08-04', self::END));
        $this->assertSame(['2026-07-30', '2026-07-30'], SamplePurchases::afterEnd('2026-07-21', '2026-07-28', self::END));
        $this->assertSame(['2026-08-10', '2026-08-17'], SamplePurchases::afterEnd('2026-08-10', '2026-08-17', self::END));
    }

    public function testProductionNeedsTheLiveFlagForLoadAndRemove(): void
    {
        foreach (['load', 'remove'] as $action) {
            $this->assertStringContainsString('--i-know-this-is-live', (string) SamplePurchases::productionRefusal('production', $action, false, 'rfourl'));
            $this->assertNull(SamplePurchases::productionRefusal('production', $action, true, 'rfourl'));
            $this->assertNull(SamplePurchases::productionRefusal('development', $action, false, 'rfourl'));
        }
    }

    public function testTheOwnerRuleConstantsLiveInOnePlace(): void
    {
        $this->assertSame(2, SamplePurchases::OWNER_REORDER_AT);
        $src = (string) file_get_contents(APPPATH . 'Libraries/SamplePurchases.php');
        $this->assertStringContainsString('PolicySimulation', $src, 'The note to align with the DSS validation backtest.');
        foreach (glob(APPPATH . '{Libraries,Commands,Controllers/Admin}/*.php', GLOB_BRACE) as $file) {
            if (basename($file) !== 'SamplePurchases.php') {
                $this->assertStringNotContainsString('OWNER_REORDER_AT =', (string) file_get_contents($file), basename($file));
            }
        }
    }
}
