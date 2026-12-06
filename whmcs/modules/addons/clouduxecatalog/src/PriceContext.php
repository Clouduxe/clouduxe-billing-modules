<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * The two currencies a product's prices involve: the Clouduxe billing currency your cost is in, and the WHMCS currency
 * the product is priced in. When they differ nothing is converted for you. WHMCS's own exchange rates (both relative to
 * WHMCS's default currency) give an estimate of your cost in the WHMCS currency, shown as a suggestion and used only to
 * warn about prices below cost.
 */
final class PriceContext
{
    /** WHMCS keeps exchange rates with five decimals. */
    public const RATE_SCALE = 5;

    /**
     * @param string   $costCurrency  the Clouduxe billing currency, such as INR
     * @param string   $sellCurrency  the WHMCS currency's code, such as USD
     * @param int      $sellCurrencyId the WHMCS currency's id (tblcurrencies.id)
     * @param int|null $costRate      WHMCS's rate for the Clouduxe currency, scaled by 10^5; null when WHMCS has none
     * @param int|null $sellRate      WHMCS's rate for the WHMCS currency, scaled by 10^5
     */
    public function __construct(
        public readonly string $costCurrency,
        public readonly string $sellCurrency,
        public readonly int $sellCurrencyId,
        public readonly ?int $costRate = null,
        public readonly ?int $sellRate = null,
    ) {
    }

    /**
     * The context for pricing in WHMCS currency $sellCurrencyId, from WHMCS's currency list.
     *
     * @param list<array{id: int, code: string, rate: string, default: bool}> $currencies
     */
    public static function from(string $costCurrency, int $sellCurrencyId, array $currencies): self
    {
        $sell = null;
        $cost = null;
        foreach ($currencies as $c) {
            if ($c['id'] === $sellCurrencyId) {
                $sell = $c;
            }
            if (strtoupper($c['code']) === strtoupper($costCurrency)) {
                $cost = $c;
            }
        }
        if ($sell === null) {
            throw new PricingError('Pick one of your WHMCS currencies to price the products in.');
        }
        $rate = static function (?array $c): ?int {
            $r = $c === null ? null : Money::parseScaled($c['rate'], self::RATE_SCALE);
            return $r !== null && $r > 0 ? $r : null;
        };
        return new self(strtoupper($costCurrency), strtoupper($sell['code']), $sellCurrencyId, $rate($cost), $rate($sell));
    }

    public function sameCurrency(): bool
    {
        return $this->costCurrency === $this->sellCurrency;
    }

    /** Whether a cost can be put in the WHMCS currency: the same currency, or both rates are known. */
    public function comparable(): bool
    {
        return $this->sameCurrency() || ($this->costRate !== null && $this->sellRate !== null);
    }

    /**
     * A cost in the WHMCS currency: itself for the same currency, else an estimate from WHMCS's rates, rounded up so
     * the below-cost guard never lets a price through by a fraction of a minor unit; null with no rate.
     */
    public function costInSellCurrency(int $cost): ?int
    {
        if ($this->sameCurrency()) {
            return $cost;
        }
        if ($this->costRate === null || $this->sellRate === null) {
            return null;
        }
        // amount in the default currency = cost / costRate; in the sell currency = that * sellRate. Minor units of each
        // currency differ by their decimals.
        $num = Money::mul(Money::mul($cost, $this->sellRate), Money::unit($this->sellCurrency));
        $den = Money::mul($this->costRate, Money::unit($this->costCurrency));
        return Money::divUp($num, $den);
    }
}
