<?php

namespace App\Libraries;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The pure math of the DSS validation (no database, no I/O): a day-by-day replay of an ordering policy, the Monte
 * Carlo year, and the Wilcoxon signed-rank test. It only MEASURES a policy; it never changes how SS, ROP, EOQ or
 * Order Qty are computed (DssFormulas does that).
 *
 * Replay of one item, one day at a time:
 *   1. an order that arrives today is added to the stock on hand;
 *   2. the day's demand is served from the stock on hand; what cannot be served is a LOST sale (no back-orders);
 *   3. review: when stock on hand + stock on order <= the reorder point, ONE order of Q pieces is placed and arrives
 *      after the lead time (at least one day).
 * The first $warm days only fill the pipeline; nothing from them is counted.
 */
class PolicySimulation
{
    /**
     * @param list<int>      $demand pieces demanded per day (warm-up days first)
     * @param int|list<int>  $lead   one lead time for every order, or the lead time of an order placed on day i
     *
     * @return array{days: int, demand: int, served: int, lost: int, stockoutDays: int, orders: int, stockDays: int,
     *               cycles: int, shortCycles: int, avgStock: float}
     */
    public static function replay(array $demand, int $warm, int $rop, int $qty, int|array $lead, int $start): array
    {
        $onHand  = $start;
        $onOrder = 0;
        $pipe    = [];
        $fixed   = is_array($lead) ? null : max(1, $lead);

        $days = 0;
        $dem = 0;
        $served = 0;
        $out = 0;
        $orders = 0;
        $stockDays = 0;
        $cycles = 0;
        $short = 0;     // cycles with unmet demand
        $curDays = 0;   // measured days in the current delivery-to-delivery interval
        $curShort = false;

        foreach ($demand as $i => $x) {
            if (isset($pipe[$i])) {
                $onHand  += $pipe[$i];
                $onOrder -= $pipe[$i];
                unset($pipe[$i]);
                if ($curDays > 0) { // a delivery closes the interval before it
                    $cycles++;
                    $short += $curShort ? 1 : 0;
                    $curDays  = 0;
                    $curShort = false;
                }
            }

            $sold = $x < $onHand ? $x : $onHand;
            $onHand -= $sold;

            if ($onHand + $onOrder <= $rop) {
                $arrive        = $i + ($fixed ?? max(1, (int) $lead[$i]));
                $pipe[$arrive] = ($pipe[$arrive] ?? 0) + $qty;
                $onOrder      += $qty;
                if ($i >= $warm) {
                    $orders++;
                }
            }

            if ($i >= $warm) {
                $days++;
                $curDays++;
                $dem       += $x;
                $served    += $sold;
                $stockDays += $onHand;
                if ($x > $sold) {
                    $out++;
                    $curShort = true;
                }
            }
        }
        if ($curDays > 0) {
            $cycles++;
            $short += $curShort ? 1 : 0;
        }

        return [
            'days' => $days, 'demand' => $dem, 'served' => $served, 'lost' => $dem - $served,
            'stockoutDays' => $out, 'orders' => $orders, 'stockDays' => $stockDays,
            'cycles' => $cycles, 'shortCycles' => $short,
            'avgStock' => $days > 0 ? $stockDays / $days : 0.0,
        ];
    }

    /**
     * Costs of a replay. Ordering = S x orders; holding = H x average stock x (days / 365); shortage = lost pieces x
     * margin (selling price - unit cost, never below 0). total excludes the shortage cost, totalWithShortage adds it.
     *
     * @return array{ordering: float, holding: float, shortage: float, total: float, totalWithShortage: float}
     */
    public static function costs(array $r, float $orderingCost, float $holdingCost, float $margin): array
    {
        $ordering = $r['orders'] * $orderingCost;
        $holding  = $r['avgStock'] * $holdingCost * $r['days'] / 365;
        $shortage = $r['lost'] * max(0.0, $margin);

        return [
            'ordering' => $ordering, 'holding' => $holding, 'shortage' => $shortage,
            'total' => $ordering + $holding, 'totalWithShortage' => $ordering + $holding + $shortage,
        ];
    }

    /**
     * 20% of the order days get a delay of 14 to 28 days, the rest keep $normal. The draws depend only on the seed
     * and the day, never on the policy, so both policies meet the same delays.
     *
     * @return list<int>
     */
    public static function delayedLeads(int $days, int $normal, int $seed, float $share = 0.2, int $min = 14, int $max = 28): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $out    = [];
        for ($i = 0; $i < $days; $i++) {
            $late  = $random->getInt(1, 100) <= (int) round($share * 100);
            $draw  = $random->getInt($min, $max); // always drawn, so the stream does not depend on the outcome
            $out[] = $late ? $draw : $normal;
        }

        return $out;
    }

    /**
     * Monte Carlo: $runs simulated years. Every simulated day is a random day of the base window (days with no
     * sales are 0), the system policy is replayed after a warm-up, starting at the system's own level.
     *
     * @param list<int> $series  the base window's daily demand
     *
     * @return array{csl: float, fill: float|null, runs: int, cycles: int, shortCycles: int, demand: int, lost: int}
     */
    public static function monteCarlo(array $series, int $rop, int $qty, int $lead, int $seed, int $runs = 1000, int $warm = 90, int $days = 365): array
    {
        $last = count($series) - 1;
        if ($last < 0) {
            return ['csl' => 1.0, 'fill' => null, 'runs' => 0, 'cycles' => 0, 'shortCycles' => 0, 'demand' => 0, 'lost' => 0];
        }
        $random = new Randomizer(new Mt19937($seed));
        $cycles = 0;
        $short  = 0;
        $dem    = 0;
        $lost   = 0;
        for ($run = 0; $run < $runs; $run++) {
            $path = [];
            for ($i = 0, $n = $warm + $days; $i < $n; $i++) {
                $path[] = $series[$random->getInt(0, $last)];
            }
            $r = self::replay($path, $warm, $rop, $qty, $lead, $rop + $qty);
            $cycles += $r['cycles'];
            $short  += $r['shortCycles'];
            $dem    += $r['demand'];
            $lost   += $r['lost'];
        }

        return [
            'csl'  => $cycles > 0 ? 1.0 - $short / $cycles : 1.0,
            'fill' => $dem > 0 ? 1.0 - $lost / $dem : null,
            'runs' => $runs, 'cycles' => $cycles, 'shortCycles' => $short, 'demand' => $dem, 'lost' => $lost,
        ];
    }

    /**
     * Wilcoxon signed-rank test, two-sided, exact. Pairs with a zero difference are dropped; ties in |difference| get
     * the average rank, and the exact distribution is then built from those ranks (doubled, so they are integers).
     * Above 60 pairs the normal approximation is used instead.
     *
     * @param list<float|int> $a first policy per item
     * @param list<float|int> $b second policy per item (same order)
     *
     * @return array{n: int, p: float|null, wPlus: float, wMinus: float, aLower: int, aHigher: int, tied: int}
     */
    public static function wilcoxon(array $a, array $b): array
    {
        $diffs = [];
        $lower = 0;
        $higher = 0;
        $tied = 0;
        foreach (array_keys($a) as $k) {
            $d = round((float) $a[$k] - (float) $b[$k], 6);
            if ($d == 0.0) {
                $tied++;
                continue;
            }
            $diffs[] = $d;
            $d < 0 ? $lower++ : $higher++;
        }
        $n = count($diffs);
        if ($n === 0) {
            return ['n' => 0, 'p' => null, 'wPlus' => 0.0, 'wMinus' => 0.0, 'aLower' => $lower, 'aHigher' => $higher, 'tied' => $tied];
        }

        $abs = array_map('abs', $diffs);
        $idx = array_keys($abs);
        usort($idx, static fn ($x, $y) => $abs[$x] <=> $abs[$y]);
        $rank = [];
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $abs[$idx[$j + 1]] == $abs[$idx[$i]]) {
                $j++;
            }
            $avg = ($i + $j) / 2 + 1; // ranks are 1-based
            for ($m = $i; $m <= $j; $m++) {
                $rank[$idx[$m]] = $avg;
            }
            $i = $j + 1;
        }
        $wPlus = 0.0;
        $wMinus = 0.0;
        foreach ($diffs as $k => $d) {
            $d > 0 ? $wPlus += $rank[$k] : $wMinus += $rank[$k];
        }
        $total = $n * ($n + 1) / 2;
        $w     = min($wPlus, $wMinus);

        if ($n > 60) {
            $mean = $total / 2;
            $sd   = sqrt($n * ($n + 1) * (2 * $n + 1) / 24);
            $z    = $sd > 0 ? (abs($w - $mean) - 0.5) / $sd : 0.0;
            $p    = min(1.0, 2 * (1 - self::normalCdf(max(0.0, $z))));

            return ['n' => $n, 'p' => $p, 'wPlus' => $wPlus, 'wMinus' => $wMinus, 'aLower' => $lower, 'aHigher' => $higher, 'tied' => $tied];
        }

        // Exact: every sign pattern is equally likely, so count the ways each doubled rank sum can happen.
        $max = (int) round(2 * $total);
        $ways = array_fill(0, $max + 1, 0.0);
        $ways[0] = 1.0;
        foreach ($rank as $r) {
            $step = (int) round(2 * $r);
            for ($s = $max; $s >= $step; $s--) {
                $ways[$s] += $ways[$s - $step];
            }
        }
        $all = 2.0 ** $n;
        $obs = (int) round(2 * $w);
        $tail = 0.0;
        for ($s = 0; $s <= $obs; $s++) {
            $tail += $ways[$s];
        }
        $p = min(1.0, 2 * $tail / $all);

        return ['n' => $n, 'p' => $p, 'wPlus' => $wPlus, 'wMinus' => $wMinus, 'aLower' => $lower, 'aHigher' => $higher, 'tied' => $tied];
    }

    private static function normalCdf(float $z): float
    {
        // Abramowitz & Stegun 7.1.26
        $t = 1 / (1 + 0.2316419 * $z);
        $d = 0.3989423 * exp(-$z * $z / 2);
        $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));

        return 1 - $p;
    }
}
