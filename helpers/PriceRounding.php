<?php

namespace Clonable\Helpers;

/**
 * Upward rounding, price per clone. Integer minor units: no float noise (149 * 1.1).
 * Mirror: roundUpPrice() in clonable-search.js, keep in sync.
 */
class PriceRounding
{
    /** Mode for a fixed ending, e.g. 0.99 or 9. */
    public const MODE_ENDING = 'ending';

    /** Endings must stay below this. */
    public const ENDING_MAX = 1000;

    /** Mode => decimals to round to; -1 = tens. */
    private const PRECISION_MODES = [
        '2'  => 2,
        '1'  => 1,
        '0'  => 0,
        '-1' => -1,
    ];

    /**
     * Smallest price >= $value on grid. <= 0 unchanged. Invalid rule: currency decimals.
     *
     * @param float      $value             Price after the clone factor.
     * @param int        $currency_decimals wc_get_price_decimals().
     * @param string     $mode              '2', '1', '0', '-1' or 'ending'.
     * @param float|null $ending            Fixed ending for mode 'ending', e.g. 0.99.
     * @return float
     */
    public static function round_up(float $value, int $currency_decimals, string $mode, ?float $ending = null): float
    {
        if ($value <= 0) {
            return $value;
        }

        $currency_decimals = max(0, $currency_decimals);
        $scale             = (10 ** $currency_decimals);
        $minor             = (int) round($value * $scale);

        $step = self::step_minor($currency_decimals, $mode, $ending);
        if ($step === null || $minor <= 0) {
            return ($minor / $scale);
        }

        if ($mode === self::MODE_ENDING) {
            // Ending in this period, else next period.
            $period_start = (intdiv($minor, $step) * $step);
            $candidate    = ($period_start + (int) round($ending * $scale));
            if ($candidate < $minor) {
                $candidate += $step;
            }

            return ($candidate / $scale);
        }

        $steps = intdiv(($minor + $step - 1), $step);

        return (($steps * $step) / $scale);
    }

    /**
     * Step (or ending period) in currency units; 0.0 = invalid.
     *
     * @param int        $currency_decimals wc_get_price_decimals().
     * @param string     $mode              '2', '1', '0', '-1' or 'ending'.
     * @param float|null $ending            Fixed ending for mode 'ending'.
     * @return float
     */
    public static function step_size(int $currency_decimals, string $mode, ?float $ending = null): float
    {
        $currency_decimals = max(0, $currency_decimals);
        $step              = self::step_minor($currency_decimals, $mode, $ending);

        return ($step === null) ? 0.0 : ($step / (10 ** $currency_decimals));
    }

    /**
     * Ending valid: > 0, < ENDING_MAX, fits decimals.
     *
     * @param float $ending   e.g. 0.99 or 9.
     * @param int   $decimals Allowed decimals.
     * @return bool
     */
    public static function is_valid_ending(float $ending, int $decimals): bool
    {
        if ($ending <= 0 || $ending >= self::ENDING_MAX) {
            return false;
        }

        $scaled = ($ending * (10 ** max(0, $decimals)));

        return abs($scaled - round($scaled)) < 1e-6;
    }

    /**
     * Grid step, minor units. Ending period: 1 below 1.00, else 10^digits (9 → 10, 49 → 100).
     *
     * @return int|null Null = invalid mode/ending.
     */
    private static function step_minor(int $currency_decimals, string $mode, ?float $ending): ?int
    {
        $scale = (10 ** $currency_decimals);

        if (isset(self::PRECISION_MODES[$mode])) {
            $precision = min(self::PRECISION_MODES[$mode], $currency_decimals);

            return (10 ** ($currency_decimals - $precision));
        }

        if ($mode !== self::MODE_ENDING || $ending === null || !self::is_valid_ending($ending, $currency_decimals)) {
            return null;
        }

        $digits = strlen( (string) (int) floor($ending));
        $period = ($ending < 1) ? 1 : (10 ** $digits);

        return ($period * $scale);
    }
}
