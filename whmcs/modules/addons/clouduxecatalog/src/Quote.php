<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * The sell prices for one WHMCS product: one size, sold in one or more regions, on the chosen billing cycles.
 *
 * WHMCS charges a product's price plus the price of the configurable option your customer picks. So:
 *  - base[months] is the product's own price: the lowest region's sell price;
 *  - delta[planId][months] is what each region adds on its "Plan" option entry (zero for the cheapest region).
 * A customer ordering a region pays base + delta, which is exactly that region's sell price.
 *
 * Every line is checked against the cost after rounding: a price below cost is refused unless the host allowed it, and
 * a price in another currency with no exchange rate to compare is refused unless the host confirmed they checked it.
 */
final class Quote
{
    /** @var array<int, int> months => base price, in the WHMCS currency's minor units */
    public array $base = [];

    /** @var array<string, array<int, int>> plan id => months => the region's extra on its Plan option entry */
    public array $delta = [];

    /**
     * @var list<array{planId: string, months: int, cost: int, costInSell: ?int, sell: int, marginBp: ?int, below: bool}>
     */
    public array $lines = [];

    /** @var list<string> cycles left out, with the reason, for the host */
    public array $notes = [];

    /** @var list<string> what keeps this product from being created, for the host */
    public array $problems = [];

    /**
     * @param string                          $label  the product's name, for messages
     * @param array<string, array<int, ?int>> $costs  plan id => months => cost in the Clouduxe currency (null: no price)
     * @param array<string, string>           $regionLabels plan id => region name, for messages
     * @param list<int>                       $cycles the cycles the host chose
     * @param array<int, string>              $typed  months => the price the host typed, for typed prices
     */
    public static function make(string $label, array $costs, array $regionLabels, array $cycles, PriceRule $rule, PriceContext $ctx, array $typed = []): self
    {
        $q = new self();
        if ($costs === []) {
            $q->problems[] = $label . ': no region is chosen.';
            return $q;
        }
        if (!$ctx->sameCurrency() && $rule->computed()) {
            throw new PricingError('Your products are priced in ' . $ctx->sellCurrency . ' in WHMCS, but Clouduxe bills you in ' . $ctx->costCurrency . '. Prices are never converted for you: choose "Type my prices" and enter ' . $ctx->sellCurrency . ' prices.');
        }
        sort($cycles);
        foreach (array_unique($cycles) as $months) {
            $missing = [];
            foreach ($costs as $planId => $byMonths) {
                // A cost of zero is not a price Clouduxe sells at: it is treated as no price, never as free.
                if (!self::sellable($byMonths[$months] ?? null)) {
                    $missing[] = $regionLabels[$planId] ?? $planId;
                }
            }
            if ($missing !== []) {
                $q->notes[] = self::cycleName($months) . ' is left out: Clouduxe has no price for it in ' . implode(', ', $missing) . '.';
                continue;
            }
            $sell = [];
            if ($rule->computed()) {
                foreach ($costs as $planId => $byMonths) {
                    $sell[$planId] = $rule->apply((int) $byMonths[$months], $months, $ctx->costCurrency);
                }
            } else {
                $price = Money::parse((string) ($typed[$months] ?? ''), $ctx->sellCurrency);
                if ($price === null) {
                    $q->problems[] = $label . ': type a ' . $ctx->sellCurrency . ' price for ' . strtolower(self::cycleName($months)) . ', such as 12.99.';
                    continue;
                }
                foreach ($costs as $planId => $byMonths) {
                    $sell[$planId] = $price;
                }
            }
            // Every region's own price must be above zero, not just the dearest one.
            if (min($sell) <= 0) {
                $q->problems[] = $label . ': the price for ' . strtolower(self::cycleName($months)) . ' is zero. A server is never given away: type a price above zero.';
                continue;
            }
            $q->base[$months] = min($sell);
            foreach ($costs as $planId => $byMonths) {
                $cost = (int) $byMonths[$months];
                $q->delta[$planId][$months] = $sell[$planId] - $q->base[$months];
                $inSell = $ctx->costInSellCurrency($cost);
                $below = $inSell !== null && $sell[$planId] < $inSell;
                $q->lines[] = [
                    'planId' => $planId,
                    'months' => $months,
                    'cost' => $cost,
                    'costInSell' => $inSell,
                    'sell' => $sell[$planId],
                    'marginBp' => $inSell === null ? null : Money::marginBasisPoints($sell[$planId], $inSell),
                    'below' => $below,
                ];
                $where = $label . ', ' . ($regionLabels[$planId] ?? $planId) . ', ' . strtolower(self::cycleName($months));
                if ($below && !$rule->allowBelowCost) {
                    $q->problems[] = $where . ': the price ' . Money::show($sell[$planId], $ctx->sellCurrency) . ' is below your cost of ' . Money::show($inSell, $ctx->sellCurrency)
                        . ($ctx->sameCurrency() ? ' (excluding tax)' : ' (excluding tax, estimated from your WHMCS exchange rates)') . '. Raise it, or tick "Allow prices below cost".';
                }
            }
        }
        if ($q->base !== [] && !$ctx->comparable() && !$rule->allowUnchecked) {
            $q->problems[] = $label . ': WHMCS has no exchange rate for ' . $ctx->costCurrency . ', so these ' . $ctx->sellCurrency . ' prices cannot be compared with your cost. Check them yourself, then tick "I checked these prices cover my cost".';
        }
        if ($q->base === [] && $q->problems === []) {
            $q->problems[] = $label . ': none of the chosen billing cycles has a Clouduxe price in every chosen region.';
        }
        return $q;
    }

    public function ok(): bool
    {
        return $this->problems === [] && $this->base !== [];
    }

    /** The months of the cycles this product is sold on. @return list<int> */
    public function cycles(): array
    {
        return array_keys($this->base);
    }

    /** Whether Clouduxe sells at this cost: a price above zero. */
    public static function sellable(mixed $cost): bool
    {
        return is_int($cost) && $cost > 0;
    }

    public static function cycleName(int $months): string
    {
        return $months === 1 ? '1 month' : $months . ' months';
    }
}
