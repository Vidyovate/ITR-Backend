<?php

namespace App\Tax;

final class Num
{
    /** Safe number: '', null, 'abc' → 0. Strings like "1,25,000" are accepted. */
    public static function n(mixed $v): float
    {
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if (is_string($v)) {
            $v = str_replace([',', '₹', ' '], '', $v);
        }

        return is_numeric($v) && is_finite((float) $v) ? (float) $v : 0.0;
    }

    public static function pos(mixed $v): float
    {
        return max(0.0, self::n($v));
    }

    /** Round half up to whole rupees (Excel ROUND behaviour). */
    public static function r(float $v): int
    {
        return (int) round($v, 0, PHP_ROUND_HALF_UP);
    }

    /** Round to nearest multiple (sec 288A / 288B use 10). */
    public static function nearest(float $v, int $multiple = 10): int
    {
        return (int) (round($v / $multiple, 0, PHP_ROUND_HALF_UP) * $multiple);
    }

    /** Round down to a multiple (interest principal is taken in multiples of 100). */
    public static function floorTo(float $v, int $multiple = 100): int
    {
        return $v <= 0 ? 0 : (int) (floor($v / $multiple) * $multiple);
    }

    public static function inr(float|int $v): string
    {
        $neg = $v < 0;
        $s = (string) abs(self::r((float) $v));
        if (strlen($s) > 3) {
            $last3 = substr($s, -3);
            $rest = substr($s, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $s = $rest . ',' . $last3;
        }

        return ($neg ? '-' : '') . '₹' . $s;
    }

    public static function get(array $a, string $path, mixed $default = null): mixed
    {
        foreach (explode('.', $path) as $k) {
            if (!is_array($a) || !array_key_exists($k, $a)) {
                return $default;
            }
            $a = $a[$k];
        }

        return $a;
    }
}
