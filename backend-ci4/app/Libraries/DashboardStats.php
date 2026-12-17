<?php

namespace App\Libraries;

/**
 * The Owner dashboard's comparison rules, kept free of the database so they can be tested on their own:
 * the This Month pill, the This Month window (1st → today vs the same days last month), and the dates
 * behind the "last 7 days" chart. The sums themselves come from SalesTransactionModel.
 */
class DashboardStats
{
    /**
     * The This Month pill and the line beside it (note '' = no line). Checked in order:
     *   this month 0  → same "No sales yet this month"          (never a ▼100%)
     *   last month 0  → same "—", "vs ₱0 · Nov 1–13"
     *   equal         → same "Same as last month"
     *   otherwise     → up/down "▲ N%" / "▼ N%", "vs ₱X · Nov 1–13"
     * $prevLabel names last month's compared dates (monthToDate()'s prev_label).
     *
     * (Sales Today has no pill: a day still in progress against a whole yesterday is not a fair comparison.)
     *
     * @return array{tone: string, text: string, note: string} tone: same | up | down
     */
    public static function vsLastMonth(float $thisMonth, float $lastMonth, string $prevLabel): array
    {
        if ($thisMonth <= 0) {
            return ['tone' => 'same', 'text' => 'No sales yet this month', 'note' => ''];
        }
        if ($lastMonth <= 0) {
            return ['tone' => 'same', 'text' => '—', 'note' => 'vs ₱0 · ' . $prevLabel];
        }
        if (round($thisMonth, 2) === round($lastMonth, 2)) {
            return ['tone' => 'same', 'text' => 'Same as last month', 'note' => ''];
        }

        return [
            'tone' => $thisMonth > $lastMonth ? 'up' : 'down',
            'text' => self::pctText($thisMonth, $lastMonth),
            'note' => 'vs ' . self::peso($lastMonth) . ' · ' . $prevLabel,
        ];
    }

    /**
     * This month from the 1st to $today, and last month from the 1st to the same day, cut to the end of last
     * month when it is shorter (Mar 31 → Feb 1–28; Mar 13 → Feb 1–13).
     *
     * @return array{from: string, to: string, prev_from: string, prev_to: string, prev_label: string, label: string}
     */
    public static function monthToDate(string $today): array
    {
        $from     = substr($today, 0, 7) . '-01';
        $prevTo   = self::addMonthsClamped($today, -1);
        $prevFrom = substr($prevTo, 0, 7) . '-01';

        $prevLabel = self::dayRange($prevFrom, $prevTo);

        return [
            'from'       => $from,
            'to'         => $today,
            'prev_from'  => $prevFrom,
            'prev_to'    => $prevTo,
            'prev_label' => $prevLabel,
            'label'      => self::dayRange($from, $today) . ' vs ' . $prevLabel,
        ];
    }

    /**
     * The dates behind weeklyTotals() (today-6 → today) and lastWeekTotals() (today-13 → today-7), oldest
     * first, for the chart's tooltips ("Wed, Dec 9"), its tooltip titles ("Wednesday": the same weekday in both
     * windows) and its legend ("Dec 12–18" / "Dec 5–11"). Same DateTime('today') arithmetic as the totals.
     *
     * @return array{current: list<string>, previous: list<string>, weekdays: list<string>, current_range: string, previous_range: string}
     */
    public static function rollingWeekDates(?string $today = null): array
    {
        $base = new \DateTimeImmutable($today ?? 'today');
        $out  = ['current' => [], 'previous' => [], 'weekdays' => []];
        for ($i = 6; $i >= 0; $i--) {
            $out['current'][]  = $base->modify("-{$i} days")->format('D, M j');
            $out['previous'][] = $base->modify('-' . ($i + 7) . ' days')->format('D, M j');
            $out['weekdays'][] = $base->modify("-{$i} days")->format('l');
        }
        $out['current_range']  = self::rangeLabel($base->modify('-6 days')->format('Y-m-d'), $base->format('Y-m-d'));
        $out['previous_range'] = self::rangeLabel($base->modify('-13 days')->format('Y-m-d'), $base->modify('-7 days')->format('Y-m-d'));

        return $out;
    }

    /**
     * "Dec 12–18" within one month, "Nov 27 – Dec 3" across two (also across a year: "Dec 29 – Jan 4"); no year.
     * (dayRange() below, used by This Month, is separate and unchanged.)
     */
    public static function rangeLabel(string $from, string $to): string
    {
        $a = new \DateTimeImmutable($from);
        $b = new \DateTimeImmutable($to);
        if ($from === $to) {
            return $a->format('M j');
        }

        return $a->format('Y-m') === $b->format('Y-m')
            ? $a->format('M j') . '–' . $b->format('j')
            : $a->format('M j') . ' – ' . $b->format('M j');
    }

    /** $date moved by whole months, the day kept or cut to the end of the month (Mar 31 - 1 month = Feb 28). */
    public static function addMonthsClamped(string $date, int $months): string
    {
        $first = (new \DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify(($months >= 0 ? '+' : '') . $months . ' months');
        $day   = min((int) substr($date, 8, 2), (int) $first->format('t'));

        return $first->format('Y-m-') . sprintf('%02d', $day);
    }

    public static function peso(float $amount): string
    {
        return '₱' . number_format(abs($amount), 0);
    }

    /** "▲ 12%" / "▼ 5%"; a change too small to round to 1% reads "<1%", never a misleading 0%. */
    private static function pctText(float $now, float $before): string
    {
        $pct  = abs($now - $before) / $before * 100;
        $text = $pct > 0 && $pct < 0.5 ? '<1%' : round($pct) . '%';

        return ($now >= $before ? '▲ ' : '▼ ') . $text;
    }

    /** "Dec 1–13", or "Dec 1" for a single day. */
    private static function dayRange(string $from, string $to): string
    {
        $a = new \DateTimeImmutable($from);
        $b = new \DateTimeImmutable($to);

        return $from === $to ? $a->format('M j') : $a->format('M j') . '–' . $b->format('j');
    }
}
