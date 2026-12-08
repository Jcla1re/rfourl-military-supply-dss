<?php

namespace App\Libraries;

/**
 * Column charts over time for the Trend Analysis > Suppliers PDF, drawn on the server as plain SVG (Dompdf can't run
 * JavaScript): stacked columns (sales or purchases by supplier) and sales vs purchases side by side for one supplier.
 * PdfCharts has no column chart with more than one series, so these live here; the axis scale and the data URI come
 * from PdfCharts (niceScale(), dataUri()), unchanged. Amounts are pesos.
 */
class SupplierTrendPdfCharts
{
    private const FONT  = 'DejaVu Sans, sans-serif';
    private const GRID  = '#EEECE5';
    private const TEXT  = '#5C6152';
    private const MUTED = '#8A8F80';
    private const SHADE = '#F2F0EA';

    /**
     * @param list<string>                                                         $labels
     * @param list<array{name: string, color: string, values: list<float|null>, hatch?: bool}> $series stacked bottom to top;
     *        hatch = a SAMPLE series (lighter, hatched, same colour; left out of the legend: see $o['legendExtra'])
     * @param array{width?: int, height?: int, shadeFrom?: int, shadeUntil?: int, shadeRuns?: list<array{0: int, 1: int}>, shadeText?: string, soFar?: int, legendExtra?: list<array>}  $o
     *        shadeRuns (each [from, until]) replaces shadeFrom / shadeUntil when given
     */
    public static function stackedColumns(array $labels, array $series, array $o = []): string
    {
        $n      = max(1, count($labels));
        $totals = array_fill(0, $n, 0.0);
        foreach ($series as $s) {
            foreach ($s['values'] as $i => $v) {
                $totals[$i] += (float) ($v ?? 0);
            }
        }
        [$svg, $plot] = self::frame($labels, max($totals), $o);
        foreach (array_keys($labels) as $i) {
            $base = 0.0;
            foreach ($series as $s) {
                $v = (float) ($s['values'][$i] ?? 0);
                if ($v <= 0) {
                    continue;
                }
                $svg .= self::bar($plot['x']($i) - $plot['bar'] / 2, $plot['y']($base + $v), $plot['bar'], $plot['y']($base) - $plot['y']($base + $v), $s['color'], ! empty($s['hatch']));
                $base += $v;
            }
        }
        // Each supplier once in the legend (its real colour), then the extra entries (the sample's hatched swatch).
        $legend = [];
        foreach ($series as $s) {
            $legend[$s['name']] ??= ['name' => $s['name'], 'color' => $s['color'], 'sample' => $s['sample'] ?? false];
        }

        return $svg . self::legend(array_merge(array_values($legend), $o['legendExtra'] ?? []), $plot) . '</svg>';
    }

    /**
     * Sales and purchases side by side per period; a period without recorded orders gets a thin light bar.
     *
     * @param list<string>     $labels
     * @param list<float>      $sales
     * @param list<float|null> $purchases null = no orders recorded yet in that period
     * @param array{purchasesSp?: list<float|null>|null, salesSp?: list<float|null>|null, sampleLabel?: string, salesSampleLabel?: string, sampleOn?: bool, emptyText?: string} $o
     *        purchasesSp / salesSp = SAMPLE purchases / sales, drawn hatched on top of the real ones (their legend entry only
     *        when there is one); sampleOn = a sample is shown ("(real)" in the legend); emptyText = written in the middle
     *        when there are no sales and no purchases. A null sale = no data in that period (the gap): no bar.
     */
    public static function pairedColumns(array $labels, array $sales, array $purchases, string $salesColor, string $buyColor, string $placeholder, array $o = []): string
    {
        $sp           = $o['purchasesSp'] ?? null;
        $ss           = $o['salesSp'] ?? null;
        $max          = max([0.0, ...array_map(static fn ($v, $i) => (float) ($v ?? 0) + (float) ($ss[$i] ?? 0), $sales, array_keys($sales)), ...array_map(static fn ($v, $i) => (float) ($v ?? 0) + (float) ($sp[$i] ?? 0), $purchases, array_keys($purchases))]);
        $o['shadeUntil'] = -1;
        $isEmpty      = $max <= 0 && ! in_array(true, array_map(static fn ($v) => $v !== null && (float) $v > 0, $purchases), true);
        $o['emptyText'] = $isEmpty ? ($o['emptyText'] ?? '') : '';
        [$svg, $plot] = self::frame($labels, $max, $o);
        $half         = $plot['bar'] / 2;
        foreach (array_keys($labels) as $i) {
            $x  = $plot['x']($i);
            $sv = (float) ($sales[$i] ?? 0);
            if ($sv > 0) {
                $svg .= self::rect($x - $half, $plot['y']($sv), $half - 1, $plot['y'](0) - $plot['y']($sv), $salesColor);
            }
            $ssv = (float) ($ss[$i] ?? 0);
            if ($ssv > 0) {
                $svg .= self::bar($x - $half, $plot['y']($sv + $ssv), $half - 1, $plot['y']($sv) - $plot['y']($sv + $ssv), $salesColor, true);
            }
            if ($purchases[$i] === null) {
                $svg .= self::rect($x + 1, $plot['y'](0) - 3, $half - 1, 3, $placeholder);
            } else {
                $pv = (float) $purchases[$i];
                if ($pv > 0) {
                    $svg .= self::rect($x + 1, $plot['y']($pv), $half - 1, $plot['y'](0) - $plot['y']($pv), $buyColor);
                }
                $sv2 = (float) ($sp[$i] ?? 0);
                if ($sv2 > 0) {
                    $svg .= self::bar($x + 1, $plot['y']($pv + $sv2), $half - 1, $plot['y']($pv) - $plot['y']($pv + $sv2), $buyColor, true);
                }
            }
        }
        $on     = $o['sampleOn'] ?? $sp !== null;
        $legend = [['name' => $on ? 'Sales (real)' : 'Sales', 'color' => $salesColor], ['name' => $on ? 'Purchases received (real)' : 'Purchases received', 'color' => $buyColor]];
        if ($ss !== null && array_sum(array_map('floatval', $ss)) > 0) {
            $legend[] = ['name' => $o['salesSampleLabel'] ?? 'Sample sales', 'color' => $salesColor, 'hatch' => true];
        }
        if ($sp !== null && array_sum(array_map('floatval', $sp)) > 0) {
            $legend[] = ['name' => $o['sampleLabel'] ?? 'Sample', 'color' => $buyColor, 'hatch' => true];
        }

        return $svg . self::legend($legend, $plot) . '</svg>';
    }

    // ------------------------------------------------------------------ helpers

    /** The canvas, the shading, the y grid with peso ticks and the x labels. @return array{0: string, 1: array} */
    private static function frame(array $labels, float $max, array $o): array
    {
        $w      = $o['width'] ?? 680;
        $h      = $o['height'] ?? 230;
        $left   = 54;
        $right  = 12;
        $top    = 18;
        $bottom = 44;
        $n      = max(1, count($labels));
        $plotW  = $w - $left - $right;
        $plotH  = $h - $top - $bottom;
        [$axisTop, $ticks] = PdfCharts::niceScale((int) ceil(max($max, SupplierTrend::MIN_AXIS))); // never a ₱1 axis
        $slot   = $plotW / $n;

        $plot = [
            'x'      => static fn (int $i): float => $left + $slot * ($i + 0.5),
            'y'      => static fn (float $v): float => $top + $plotH - ($v / $axisTop) * $plotH,
            'bar'    => min(46, $slot * 0.62),
            'left'   => $left,
            'bottomY' => $h - 8,
            'width'  => $w,
        ];

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">'
            . self::rect(0, 0, $w, $h, '#FFFFFF');

        $runs = $o['shadeRuns'] ?? (($o['shadeUntil'] ?? -1) >= 0 ? [[max(0, $o['shadeFrom'] ?? 0), $o['shadeUntil']]] : []);
        $muted = [];
        foreach ($runs as [$shadeFrom, $shadeUntil]) {
            $start = $left + $slot * $shadeFrom;
            $edge  = $shadeUntil >= $n - 1 ? $left + $plotW : $left + $slot * ($shadeUntil + 1);
            $svg .= self::rect($start, $top, $edge - $start, $plotH, self::SHADE);
            // The short label only when it fits the shaded width (DejaVu Sans: about 0.6 em a character); the full
            // sentence is in the note under the chart.
            $label = $o['shadeText'] ?? '';
            if ($label !== '' && mb_strlen($label) * 9 * 0.6 <= $edge - $start - 4) {
                $svg .= self::text(($start + $edge) / 2, $top + $plotH / 2, $label, 9, self::MUTED, 'middle');
            }
            for ($i = $shadeFrom; $i <= $shadeUntil; $i++) {
                $muted[$i] = true;
            }
        }
        foreach ($ticks as $t) {
            $y    = $plot['y']((float) $t);
            $svg .= '<line x1="' . self::n($left) . '" y1="' . self::n($y) . '" x2="' . self::n($left + $plotW) . '" y2="' . self::n($y) . '" stroke="' . self::GRID . '" stroke-width="1"/>';
            $svg .= self::text($left - 6, $y + 3, self::short($t), 8, self::TEXT, 'end');
        }
        foreach ($labels as $i => $label) {
            $svg .= self::text($plot['x']($i), $top + $plotH + 13, $label, 7.5, isset($muted[$i]) ? self::MUTED : self::TEXT, 'middle');
        }
        if (($o['emptyText'] ?? '') !== '') {
            $svg .= self::text($left + $plotW / 2, $top + $plotH * 0.45, $o['emptyText'], 10, self::TEXT, 'middle');
        }
        $soFar = $o['soFar'] ?? -1;
        if ($soFar >= 0) {
            $svg .= self::text($plot['x']($soFar), $top - 6, 'so far', 7.5, self::MUTED, 'middle');
        }

        return [$svg, $plot];
    }

    /** @param list<array{name: string, color: string}> $series */
    private static function legend(array $series, array $plot): string
    {
        $svg = '';
        $x   = $plot['left'];
        foreach ($series as $s) {
            $name = $s['name'] . (! empty($s['sample']) ? ' (Sample)' : ''); // as on the page and in the PDF table
            $svg .= self::bar($x, $plot['bottomY'] - 8, 8, 8, $s['color'], ! empty($s['hatch']));
            $svg .= self::text($x + 11, $plot['bottomY'], $name, 8, self::TEXT);
            $x   += 22 + mb_strlen($name) * 8 * 0.56;
            if ($x > $plot['width'] - 60) {
                break;
            }
        }

        return $svg;
    }

    /** ₱0, ₱500, ₱8k, ₱1.5M */
    private static function short(int $v): string
    {
        return match (true) {
            $v >= 1_000_000 => '₱' . rtrim(rtrim(number_format($v / 1_000_000, 1, '.', ''), '0'), '.') . 'M',
            $v >= 1_000     => '₱' . rtrim(rtrim(number_format($v / 1_000, 1, '.', ''), '0'), '.') . 'k',
            default         => '₱' . $v,
        };
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** A bar: solid, or (a SAMPLE bar) the colour lightened with diagonal lines of the colour and an outline. */
    private static function bar(float $x, float $y, float $w, float $h, string $color, bool $hatch): string
    {
        if (! $hatch) {
            return self::rect($x, $y, $w, $h, $color);
        }
        $w   = max(0, $w);
        $h   = max(0, $h);
        $out = self::rect($x, $y, $w, $h, self::lighten($color, 0.7));
        $c   = htmlspecialchars($color, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        // Lines "/" every 4px, cut to the bar: points (x+u, y+h-(k-u)) with 0 <= u <= w and 0 <= k-u <= h.
        for ($k = 2; $k < $w + $h; $k += 4) {
            $u1   = max(0, $k - $h);
            $u2   = min($w, $k);
            $out .= '<line x1="' . self::n($x + $u1) . '" y1="' . self::n($y + $h - ($k - $u1)) . '" x2="' . self::n($x + $u2) . '" y2="' . self::n($y + $h - ($k - $u2)) . '" stroke="' . $c . '" stroke-width="0.8"/>';
        }

        return $out . '<rect x="' . self::n($x) . '" y="' . self::n($y) . '" width="' . self::n($w) . '" height="' . self::n($h) . '" fill="none" stroke="' . $c . '" stroke-width="0.6"/>';
    }

    /** #RRGGBB mixed with white ($amount 0..1 of white). */
    private static function lighten(string $hex, float $amount): string
    {
        if (preg_match('/^#([0-9a-f]{6})$/i', $hex, $m) !== 1) {
            return $hex;
        }
        $rgb = array_map(static fn ($c) => (int) round(hexdec($c) + (255 - hexdec($c)) * $amount), str_split($m[1], 2));

        return sprintf('#%02X%02X%02X', ...$rgb);
    }

    private static function rect(float $x, float $y, float $w, float $h, string $fill): string
    {
        return '<rect x="' . self::n($x) . '" y="' . self::n($y) . '" width="' . self::n(max(0, $w)) . '" height="' . self::n(max(0, $h)) . '" fill="' . htmlspecialchars($fill, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/>';
    }

    private static function text(float $x, float $y, string $text, float $size, string $fill, string $anchor = 'start'): string
    {
        return '<text x="' . self::n($x) . '" y="' . self::n($y) . '" font-family="' . self::FONT . '" font-size="' . self::n($size)
            . '" fill="' . $fill . '" text-anchor="' . $anchor . '">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text>';
    }
}
