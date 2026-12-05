<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * How a host turns their Clouduxe cost into their own sell price:
 *  - markup: cost plus a percent of cost (up to two decimals, such as 25 or 12.5), rounded half up to the minor unit;
 *  - fixed:  cost plus a fixed amount per month of the cycle (2.00 a month is 24.00 on a 12-month cycle);
 *  - typed:  the host types every price.
 *
 * Rounding (markup and fixed only): none; up to the next whole unit (.00); or up to the next price ending in .99.
 * Rounding always goes up, so it can never take a price below the computed one. Typed prices are used as typed.
 *
 * allowBelowCost lets a price sit below cost (only typed prices can). allowUnchecked lets prices in another currency go
 * through when WHMCS has no exchange rate to compare them with the cost.
 */
final class PriceRule
{
    public const MARKUP = 'markup';
    public const FIXED = 'fixed';
    public const TYPED = 'typed';

    public const ROUND_NONE = 'none';
    public const ROUND_WHOLE = 'whole';
    public const ROUND_99 = '99';

    /** A markup of at most 1000%. */
    private const MAX_PERCENT_BP = 100_000;

    public function __construct(
        public readonly string $mode,
        public readonly int $percentBp = 0,
        public readonly int $fixedPerMonth = 0,
        public readonly string $rounding = self::ROUND_NONE,
        public readonly bool $allowBelowCost = false,
        public readonly bool $allowUnchecked = false,
    ) {
        if (!in_array($mode, [self::MARKUP, self::FIXED, self::TYPED], true)) {
            throw new PricingError('Choose how to price: a markup percent, a fixed amount, or your own typed prices.');
        }
        if (!in_array($rounding, [self::ROUND_NONE, self::ROUND_WHOLE, self::ROUND_99], true)) {
            throw new PricingError('Choose a rounding: none, to .00, or to .99.');
        }
        if ($percentBp < 0 || $percentBp > self::MAX_PERCENT_BP || $fixedPerMonth < 0 || $fixedPerMonth > Money::MAX_MINOR) {
            throw new PricingError('The markup must be from 0 to 1000 percent, and the fixed amount zero or more.');
        }
    }

    /**
     * The rule from the admin page's form fields: mode, markup (a percent), fixed (an amount in $currency), rounding,
     * below_cost and unchecked_ok (ticked boxes).
     */
    public static function fromInput(array $in, string $currency): self
    {
        $mode = is_string($in['mode'] ?? null) ? $in['mode'] : '';
        $rounding = is_string($in['rounding'] ?? null) && $in['rounding'] !== '' ? $in['rounding'] : self::ROUND_NONE;
        $percent = 0;
        $fixed = 0;
        if ($mode === self::MARKUP) {
            $percent = Money::parseScaled($in['markup'] ?? '', 2);
            if ($percent === null) {
                throw new PricingError('Type the markup as a percent, such as 25 or 12.5.');
            }
        } elseif ($mode === self::FIXED) {
            $fixed = Money::parse((string) (is_scalar($in['fixed'] ?? null) ? $in['fixed'] : ''), $currency);
            if ($fixed === null) {
                throw new PricingError('Type the fixed amount per month as a plain amount in ' . $currency . ', such as 2 or 2.50.');
            }
        }
        return new self($mode, (int) $percent, (int) $fixed, $rounding, self::ticked($in['below_cost'] ?? null), self::ticked($in['unchecked_ok'] ?? null));
    }

    /** The sell price for a cost of $cost minor units on a $months-month cycle, in the same currency. */
    public function apply(int $cost, int $months, string $currency): int
    {
        if ($cost < 0 || $months < 1) {
            throw new \InvalidArgumentException('A cost is never negative and a cycle is at least one month.');
        }
        $sell = match ($this->mode) {
            self::MARKUP => $cost + Money::divHalfUp(Money::mul($cost, $this->percentBp), 10_000),
            self::FIXED => $cost + Money::mul($this->fixedPerMonth, $months),
            default => throw new \LogicException('Typed prices are not computed from cost.'),
        };
        return self::round($sell, $this->rounding, $currency);
    }

    /** Rounds a price up: to the next whole unit, or to the next amount ending in .99 (whole units for a currency with no minor unit). */
    public static function round(int $minor, string $rounding, string $currency): int
    {
        $unit = Money::unit($currency);
        if ($rounding === self::ROUND_NONE || $unit === 1) {
            return $minor;
        }
        $up = static fn (int $v): int => $v % $unit === 0 ? $v : $v + ($unit - $v % $unit);
        return $rounding === self::ROUND_99 ? $up($minor + 1) - 1 : $up($minor);
    }

    public function computed(): bool
    {
        return $this->mode !== self::TYPED;
    }

    public function describe(string $currency): string
    {
        $what = match ($this->mode) {
            self::MARKUP => Money::showPercent($this->percentBp) . ' markup on cost',
            self::FIXED => Money::show($this->fixedPerMonth, $currency) . ' a month on top of cost',
            default => 'your own typed prices',
        };
        // A currency with no minor unit has nothing after the point to round: say nothing about .00 or .99 there.
        if ($this->computed() && $this->rounding !== self::ROUND_NONE && Money::unit($currency) > 1) {
            $what .= $this->rounding === self::ROUND_99 ? ', rounded up to .99' : ', rounded up to .00';
        }
        return $what;
    }

    /** @return array{mode: string, percentBp: int, fixedPerMonth: int, rounding: string} */
    public function toArray(): array
    {
        return ['mode' => $this->mode, 'percentBp' => $this->percentBp, 'fixedPerMonth' => $this->fixedPerMonth, 'rounding' => $this->rounding];
    }

    /** The rule recorded with a product, or null when the record is not one. Below-cost permissions are never stored. */
    public static function fromArray(mixed $a): ?self
    {
        if (!is_array($a)) {
            return null;
        }
        try {
            return new self((string) ($a['mode'] ?? ''), (int) ($a['percentBp'] ?? 0), (int) ($a['fixedPerMonth'] ?? 0), (string) ($a['rounding'] ?? self::ROUND_NONE));
        } catch (PricingError) {
            return null;
        }
    }

    private static function ticked(mixed $v): bool
    {
        return in_array($v, ['1', 'on', 'yes', true, 1], true);
    }
}
