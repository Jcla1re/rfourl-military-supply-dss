<?php

use App\Libraries\PolicySimulation as P;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * DSS validation, the pure parts (no database): the day-by-day replay of a policy, its costs, the delayed deliveries,
 * the Monte Carlo year and the Wilcoxon signed-rank test, all checked by hand.
 *
 * @internal
 */
final class PolicySimulationTest extends CIUnitTestCase
{
    public function testAReplayByHand(): void
    {
        // Start 5, ROP 2, order 10 arriving after 2 days. Day 0 sells 3 (2 left <= ROP: order, arrives day 2),
        // day 1 wants 3 and sells 2 (1 lost), day 2 the order arrives.
        $r = P::replay([3, 3, 0, 0, 0, 0], 0, 2, 10, 2, 5);

        $this->assertSame([6, 6, 5, 1, 1, 1], [$r['days'], $r['demand'], $r['served'], $r['lost'], $r['stockoutDays'], $r['orders']]);
        $this->assertSame(42, $r['stockDays'], 'End-of-day stock: 2, 0, 10, 10, 10, 10.');
        $this->assertEqualsWithDelta(7.0, $r['avgStock'], 1e-9);
        $this->assertSame([2, 1], [$r['cycles'], $r['shortCycles']], 'Cycle 1 (before the delivery) ran short, cycle 2 did not.');
    }

    public function testTheWarmUpDaysAreNotCountedButTheirOrdersArrive(): void
    {
        $r = P::replay([3, 3, 0, 0, 0, 0], 2, 2, 10, 2, 5);

        $this->assertSame([4, 0, 0, 0, 0], [$r['days'], $r['demand'], $r['lost'], $r['stockoutDays'], $r['orders']]);
        $this->assertSame(40, $r['stockDays'], 'The warm-up order arrived on day 2: 10 pieces for each of the 4 measured days.');
        $this->assertSame([1, 0], [$r['cycles'], $r['shortCycles']]);
    }

    public function testStockOnOrderCountsSoThePolicyDoesNotOrderTwice(): void
    {
        // Start 6, ROP 4, order 5 after 3 days, 1 a day. Day 1 (4 left) orders; on days 2-3 the 5 on order keep it from ordering
        // again; it arrives on day 4; day 6 (4 left again) orders once more. Two orders, nothing lost.
        $r = P::replay(array_fill(0, 10, 1), 0, 4, 5, 3, 6);

        $this->assertSame([2, 0, 10], [$r['orders'], $r['lost'], $r['served']]);
    }

    public function testALeadTimeIsAtLeastOneDayAndCanBeSetPerOrderDay(): void
    {
        $same = P::replay([5, 5, 5, 5], 0, 3, 10, 0, 6);
        $one  = P::replay([5, 5, 5, 5], 0, 3, 10, 1, 6);
        $this->assertSame($one, $same, 'A lead time of 0 behaves as 1 day.');

        $this->assertSame($one, P::replay([5, 5, 5, 5], 0, 3, 10, [1, 1, 1, 1], 6), 'The same lead time every day is the same as one number.');
        $slow = P::replay([5, 5, 5, 5], 0, 3, 10, [1, 1, 3, 3], 6);
        $this->assertGreaterThan($one['lost'], $slow['lost'], 'The order placed on day 2 takes the lead time of day 2 (3 days).');
    }

    public function testCostsByHand(): void
    {
        $r = P::replay([3, 3, 0, 0, 0, 0], 0, 2, 10, 2, 5);
        $c = P::costs($r, 500.0, 73.0, 30.0);

        $this->assertEqualsWithDelta(500.0, $c['ordering'], 1e-9);
        $this->assertEqualsWithDelta(7 * 73 * 6 / 365, $c['holding'], 1e-9, 'H x average stock x days / 365.');
        $this->assertEqualsWithDelta(30.0, $c['shortage'], 1e-9, '1 lost piece x margin 30.');
        $this->assertEqualsWithDelta(500 + 7 * 73 * 6 / 365, $c['total'], 1e-9);
        $this->assertEqualsWithDelta($c['total'] + 30, $c['totalWithShortage'], 1e-9);
        $this->assertEqualsWithDelta(0.0, P::costs($r, 500.0, 73.0, -5.0)['shortage'], 1e-9, 'A negative margin is no shortage cost.');
    }

    public function testDelaysAreTheSameForBothPoliciesAndFollowTheSeed(): void
    {
        $a = P::delayedLeads(5000, 7, 99);
        $this->assertSame($a, P::delayedLeads(5000, 7, 99));
        $this->assertNotSame($a, P::delayedLeads(5000, 7, 100));

        $late = array_filter($a, static fn ($l) => $l !== 7);
        $this->assertEqualsWithDelta(0.2, count($late) / 5000, 0.02, '20% of orders are delayed.');
        $this->assertGreaterThanOrEqual(14, min($late));
        $this->assertLessThanOrEqual(28, max($late));
    }

    public function testMonteCarloUsesAFixedSeed(): void
    {
        $series = array_merge(array_fill(0, 300, 0), [4, 6, 1, 9, 2]);
        $one    = P::monteCarlo($series, 3, 12, 5, 7, 40);

        $this->assertSame($one, P::monteCarlo($series, 3, 12, 5, 7, 40));
        $this->assertNotSame($one, P::monteCarlo($series, 3, 12, 5, 8, 40));
        $this->assertSame(40, $one['runs']);
        $this->assertGreaterThan(0, $one['cycles']);
        $this->assertGreaterThanOrEqual(0.0, $one['csl']);
        $this->assertLessThanOrEqual(1.0, $one['csl']);
    }

    public function testMonteCarloWithNoDemandNeverRunsShort(): void
    {
        $r = P::monteCarlo(array_fill(0, 50, 0), 2, 10, 5, 1, 10);

        $this->assertSame(1.0, $r['csl']);
        $this->assertNull($r['fill']);
        $this->assertSame(['csl' => 1.0, 'fill' => null, 'runs' => 0, 'cycles' => 0, 'shortCycles' => 0, 'demand' => 0, 'lost' => 0], P::monteCarlo([], 2, 10, 5, 1));
    }

    public function testWilcoxonAgainstAKnownExample(): void
    {
        // The classic nine-pair example: W- = 5 (ranks 2 and 3), exactly 10 of the 512 sign patterns give 5 or less.
        $a = [1.83, 0.50, 1.62, 2.48, 1.68, 1.88, 1.55, 3.06, 1.30];
        $b = [0.878, 0.647, 0.598, 2.05, 1.06, 1.29, 1.06, 3.14, 1.29];
        $w = P::wilcoxon($a, $b);

        $this->assertSame(9, $w['n']);
        $this->assertEqualsWithDelta(40.0, $w['wPlus'], 1e-9);
        $this->assertEqualsWithDelta(5.0, $w['wMinus'], 1e-9);
        $this->assertEqualsWithDelta(2 * 10 / 512, $w['p'], 1e-9);
    }

    public function testWilcoxonAllOneWayAndTiesAndEqualPairs(): void
    {
        $five = P::wilcoxon([2, 3, 4, 5, 6], [1, 1, 1, 1, 1]);
        $this->assertEqualsWithDelta(2 / 32, $five['p'], 1e-9, 'Five pairs all one way: the smallest possible two-sided p is 2/32.');
        $this->assertSame([0, 5], [$five['aLower'], $five['aHigher']]);

        $tied = P::wilcoxon([2, 2, 0], [1, 1, 1]); // differences +1 +1 -1: all ranks 2
        $this->assertSame(3, $tied['n']);
        $this->assertEqualsWithDelta(1.0, $tied['p'], 1e-9);

        $equal = P::wilcoxon([4, 5], [4, 5]);
        $this->assertSame([0, null, 2], [$equal['n'], $equal['p'], $equal['tied']], 'Equal pairs are dropped; nothing left means no test.');

        $this->assertSame([1, 2], [P::wilcoxon([3, 1, 1], [1, 1, 1])['n'], P::wilcoxon([3, 1, 1], [1, 1, 1])['tied']], 'Two equal pairs dropped from three.');
    }
}
