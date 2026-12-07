<?php

namespace App\Stats;

use App\Twig\AppExtension;

/**
 * Change of a figure compared with the previous period, for the tiles:
 * "+3", "−1 h 30", "+12 pts". Tone says whether the change is good news.
 */
final class Trend
{
    /**
     * @param 'count'|'minutes'|'percent' $unit
     *
     * @return ?array{label: string, direction: string, tone: string}
     */
    public static function compare(int|float|null $current, int|float|null $previous, string $unit = 'count', bool $higherIsBetter = true): ?array
    {
        if (null === $current || null === $previous) {
            return null;
        }
        $diff = $current - $previous;
        if (0 == $diff) {
            return ['label' => '=', 'direction' => 'flat', 'tone' => 'neutral'];
        }
        $sign = $diff > 0 ? '+' : '−';
        $abs = abs($diff);
        $label = match ($unit) {
            'minutes' => $sign.AppExtension::duration($abs),
            'percent' => $sign.round($abs).' pts',
            default => $sign.(is_float($abs) ? str_replace('.', ',', (string) round($abs, 1)) : $abs),
        };

        return [
            'label' => $label,
            'direction' => $diff > 0 ? 'up' : 'down',
            'tone' => ($diff > 0) === $higherIsBetter ? 'good' : 'bad',
        ];
    }
}
