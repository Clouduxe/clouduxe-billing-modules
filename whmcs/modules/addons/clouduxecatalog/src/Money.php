<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * Money as integers in a currency's smallest unit (paise, cents), the way the Clouduxe API sends it. There is no float
 * anywhere in the money path: typed prices, WHMCS's stored decimals and exchange rates are parsed from their text with
 * a strict pattern into integers, and written back as text.
 *
 * Rounding rule, stated once: every division of money rounds half up (divHalfUp). Prices are never negative here.
 */
final class Money
{
    /** Currencies with no minor unit. Every other currency has two decimals. */
    private const ZERO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** The most a price may be, in minor units, so that later multiplications stay far from PHP_INT_MAX. */
    public const MAX_MINOR = 99_999_999_999;

    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMALS, true) ? 0 : 2;
    }

    /** 10 to the power of the currency's decimals: 100 for INR and USD. */
    public static function unit(string $currency): int
    {
        return 10 ** self::decimals($currency);
    }

    /**
     * The one rounding rule for money: $num / $den, rounded half up. Both must be zero or more; $den above zero.
     * Written with the remainder, so it never multiplies (and never overflows).
     */
    public static function divHalfUp(int $num, int $den): int
    {
        if ($num < 0 || $den <= 0) {
            throw new \InvalidArgumentException('divHalfUp takes a non-negative numerator and a positive denominator.');
        }
        $q = intdiv($num, $den);
        $r = $num % $den;
        return $r >= $den - $r ? $q + 1 : $q;
    }

    /**
     * $num / $den, rounded up: for an estimate that must never come out below the true amount (a cost converted with
     * WHMCS's rates). Both must be zero or more; $den above zero.
     */
    public static function divUp(int $num, int $den): int
    {
        if ($num < 0 || $den <= 0) {
            throw new \InvalidArgumentException('divUp takes a non-negative numerator and a positive denominator.');
        }
        return intdiv($num, $den) + ($num % $den > 0 ? 1 : 0);
    }

    /** $a * $b, refusing a result that would overflow. */
    public static function mul(int $a, int $b): int
    {
        if ($a !== 0 && $b !== 0 && abs($a) > intdiv(PHP_INT_MAX, abs($b))) {
            throw new PricingError('This amount is too large to work with.');
        }
        return $a * $b;
    }

    /**
     * A price a host typed, such as 12.99 or 1299, as minor units. Null when it is not a plain non-negative amount
     * with at most the currency's decimals (no thousands separators, no currency sign).
     */
    public static function parse(string $text, string $currency): ?int
    {
        $text = trim($text);
        $dec = self::decimals($currency);
        $pattern = $dec === 0 ? '/\A(\d{1,12})\z/' : '/\A(\d{1,12})(?:\.(\d{1,' . $dec . '}))?\z/';
        if (preg_match($pattern, $text, $m) !== 1) {
            return null;
        }
        $minor = (int) $m[1] * self::unit($currency);
        if ($dec > 0 && isset($m[2]) && $m[2] !== '') {
            $minor += (int) str_pad($m[2], $dec, '0');
        }
        return $minor <= self::MAX_MINOR ? $minor : null;
    }

    /**
     * A decimal WHMCS stored (tblpricing, such as "12.99" or "-1.00") as minor units of a two-decimal or zero-decimal
     * currency. Null for a negative value (WHMCS's "this cycle is off") or anything that is not a decimal.
     */
    public static function fromStored(mixed $value, string $currency): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match('/\A(\d{1,12})(?:\.(\d+))?\z/', trim($value), $m) !== 1) {
            return null;
        }
        $dec = self::decimals($currency);
        $minor = (int) $m[1] * self::unit($currency);
        $frac = $m[2] ?? '';
        if ($dec > 0) {
            // WHMCS stores two decimals; anything past the currency's decimals rounds half up.
            $digits = str_pad($frac, $dec + 1, '0');
            $minor += (int) substr($digits, 0, $dec);
            if ((int) $digits[$dec] >= 5) {
                $minor++;
            }
        } elseif ($frac !== '' && (int) $frac[0] >= 5) {
            $minor++;
        }
        return $minor;
    }

    /** Minor units as the plain decimal WHMCS stores: 129900 INR is "1299.00". */
    public static function toStored(int $minor, string $currency): string
    {
        if ($minor < 0) {
            throw new \InvalidArgumentException('A stored price is never negative here.');
        }
        $dec = self::decimals($currency);
        if ($dec === 0) {
            return (string) $minor;
        }
        $unit = self::unit($currency);
        return intdiv($minor, $unit) . '.' . str_pad((string) ($minor % $unit), $dec, '0', STR_PAD_LEFT);
    }

    /** Minor units for people: "INR 1,299.00". Negative amounts (a loss) carry a minus sign. */
    public static function show(int $minor, string $currency): string
    {
        $sign = $minor < 0 ? '-' : '';
        $stored = self::toStored(abs($minor), $currency);
        $parts = explode('.', $stored);
        $whole = strrev(implode(',', str_split(strrev($parts[0]), 3)));
        return strtoupper($currency) . ' ' . $sign . $whole . (isset($parts[1]) ? '.' . $parts[1] : '');
    }

    /**
     * A non-negative decimal (a percent such as 12.5, a WHMCS exchange rate such as 0.01200) as an integer scaled by
     * 10^$scale: parseScaled("12.5", 2) is 1250. Null when it is not a plain decimal or has more than $scale decimals.
     */
    public static function parseScaled(mixed $text, int $scale): ?int
    {
        if (is_int($text)) {
            $text = (string) $text;
        }
        if (!is_string($text) || preg_match('/\A(\d{1,9})(?:\.(\d+))?\z/', trim($text), $m) !== 1) {
            return null;
        }
        $frac = rtrim($m[2] ?? '', '0');
        if (strlen($frac) > $scale) {
            return null;
        }
        return (int) $m[1] * 10 ** $scale + ($scale > 0 ? (int) str_pad($frac, $scale, '0') : 0);
    }

    /** Margin as basis points of the cost (1250 is 12.50%), or null for a zero cost. Rounded half up away from zero. */
    public static function marginBasisPoints(int $sell, int $cost): ?int
    {
        if ($cost <= 0) {
            return null;
        }
        $diff = $sell - $cost;
        $bp = self::divHalfUp(self::mul(abs($diff), 10000), $cost);
        return $diff < 0 ? -$bp : $bp;
    }

    /** Basis points for people: 1250 is "12.50%". */
    public static function showPercent(?int $bp): string
    {
        if ($bp === null) {
            return 'n/a';
        }
        $sign = $bp < 0 ? '-' : '';
        $bp = abs($bp);
        return $sign . intdiv($bp, 100) . '.' . str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT) . '%';
    }
}
