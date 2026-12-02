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
     * @param list<array{name: string, color: string, values: list<float|null>}> $series stacked bottom to top
     * @param array{width?: int, height?: int, shadeUntil?: int, shadeText?: string, soFar?: int}  $o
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
                $svg .= self::rect($plot['x']($i) - $plot['bar'] / 2, $plot['y']($base + $v), $plot['bar'], $plot['y']($base) - $plot['y']($base + $v), $s['color']);
                $base += $v;
            }
        }

        return $svg . self::legend($series, $plot) . '</svg>';
    }

    /**
     * Sales and purchases side by side per period; a period without recorded orders gets a thin light bar.
     *
     * @param list<string>     $labels
     * @param list<float>      $sales
     * @param list<float|null> $purchases null = no orders recorded yet in that period
     */
    public static function pairedColumns(array $labels, array $sales, array $purchases, string $salesColor, string $buyColor, string $placeholder, array $o = []): string
    {
        $max          = max([1.0, ...array_map('floatval', $sales), ...array_map(static fn ($v) => (float) ($v ?? 0), $purchases)]);
        $o['shadeUntil'] = -1;
        [$svg, $plot] = self::frame($labels, $max, $o);
        $half         = $plot['bar'] / 2;
        foreach (array_keys($labels) as $i) {
            $x  = $plot['x']($i);
            $sv = (float) ($sales[$i] ?? 0);
            if ($sv > 0) {
                $svg .= self::rect($x - $half, $plot['y']($sv), $half - 1, $plot['y'](0) - $plot['y']($sv), $salesColor);
            }
            if ($purchases[$i] === null) {
                $svg .= self::rect($x + 1, $plot['y'](0) - 3, $half - 1, 3, $placeholder);
            } elseif ((float) $purchases[$i] > 0) {
                $pv   = (float) $purchases[$i];
                $svg .= self::rect($x + 1, $plot['y']($pv), $half - 1, $plot['y'](0) - $plot['y']($pv), $buyColor);
            }
        }

        return $svg . self::legend([['name' => 'Sales', 'color' => $salesColor], ['name' => 'Purchases received', 'color' => $buyColor]], $plot) . '</svg>';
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
        [$axisTop, $ticks] = PdfCharts::niceScale((int) ceil($max));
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

        $shadeUntil = $o['shadeUntil'] ?? -1;
        if ($shadeUntil >= 0) {
            $edge = $shadeUntil >= $n - 1 ? $left + $plotW : $left + $slot * ($shadeUntil + 1);
            $svg .= self::rect($left, $top, $edge - $left, $plotH, self::SHADE);
            $svg .= self::text(($left + $edge) / 2, $top + $plotH / 2, $o['shadeText'] ?? '', 9, self::MUTED, 'middle');
        }
        foreach ($ticks as $t) {
            $y    = $plot['y']((float) $t);
            $svg .= '<line x1="' . self::n($left) . '" y1="' . self::n($y) . '" x2="' . self::n($left + $plotW) . '" y2="' . self::n($y) . '" stroke="' . self::GRID . '" stroke-width="1"/>';
            $svg .= self::text($left - 6, $y + 3, self::short($t), 8, self::TEXT, 'end');
        }
        foreach ($labels as $i => $label) {
            $svg .= self::text($plot['x']($i), $top + $plotH + 13, $label, 7.5, $shadeUntil >= $i ? self::MUTED : self::TEXT, 'middle');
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
            $svg .= self::rect($x, $plot['bottomY'] - 8, 8, 8, $s['color']);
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
