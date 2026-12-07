<?php

namespace App\Stats;

/**
 * Geometry of a simple column chart drawn as inline SVG (no JavaScript library).
 * Columns are at most 24 px wide, rounded on top, square on the baseline.
 */
final class ColumnChart
{
    public const WIDTH = 720;
    public const HEIGHT = 240;
    private const LEFT = 36;
    private const RIGHT = 8;
    private const TOP = 22;
    private const BOTTOM = 28;
    private const MAX_COLUMN = 24;

    /**
     * Values can be decimal (hours): the axis then goes up to a whole number of hours.
     *
     * @param list<array{label: string, value: int|float, title: string, display?: string}> $points
     */
    public static function build(array $points): array
    {
        $count = max(1, count($points));
        $plotWidth = self::WIDTH - self::LEFT - self::RIGHT;
        $plotHeight = self::HEIGHT - self::TOP - self::BOTTOM;
        $max = max([0, ...array_map(static fn (array $p): int|float => $p['value'], $points)]);
        $top = self::niceMax((int) ceil($max));
        $step = $top / 4;

        $band = $plotWidth / $count;
        $width = min(self::MAX_COLUMN, max(4, $band * 0.6));
        $labelEvery = (int) max(1, ceil($count / 8));
        $maxIndex = null;
        foreach ($points as $i => $p) {
            if ($p['value'] > 0 && (null === $maxIndex || $p['value'] >= $points[$maxIndex]['value'])) {
                $maxIndex = $i;
            }
        }

        $columns = [];
        foreach ($points as $i => $p) {
            $h = 0 === $top ? 0 : $p['value'] / $top * $plotHeight;
            $x = self::LEFT + $i * $band + ($band - $width) / 2;
            $columns[] = [
                'x' => round($x, 1),
                'y' => round(self::TOP + $plotHeight - $h, 1),
                'width' => round($width, 1),
                'height' => round($h, 1),
                'center' => round($x + $width / 2, 1),
                'bandX' => round(self::LEFT + $i * $band, 1),
                'bandWidth' => round($band, 1),
                'value' => $p['value'],
                'display' => $p['display'] ?? (string) $p['value'],
                'title' => $p['title'],
                'label' => $p['label'],
                'showLabel' => 0 === $i % $labelEvery || $i === $count - 1,
                // Label selectively: only the highest column carries its value.
                'showValue' => $i === $maxIndex,
            ];
        }

        $ticks = [];
        for ($k = 0; $k <= 4; ++$k) {
            $value = $step * $k;
            $ticks[] = ['value' => $value, 'y' => round(self::TOP + $plotHeight - (0 === $top ? 0 : $value / $top * $plotHeight), 1)];
        }

        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'left' => self::LEFT,
            'right' => self::WIDTH - self::RIGHT,
            'baseline' => self::TOP + $plotHeight,
            'top' => self::TOP,
            'columns' => $columns,
            'ticks' => $ticks,
            'isEmpty' => $max <= 0,
        ];
    }

    /** A round axis maximum divisible by 4 (4, 8, 12, 20, 40…), so the 4 grid steps are whole numbers. */
    public static function niceMax(int $max): int
    {
        if ($max <= 0) {
            return 4;
        }
        foreach ([4, 8, 12, 16, 20, 40, 60, 80, 100, 200, 400, 800, 1000] as $candidate) {
            if ($max <= $candidate) {
                return $candidate;
            }
        }

        return (int) (ceil($max / 400) * 400);
    }
}
