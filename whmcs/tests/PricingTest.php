<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\WhmcsCatalog\Money;
use Clouduxe\BillingModules\WhmcsCatalog\PriceContext;
use Clouduxe\BillingModules\WhmcsCatalog\PriceRule;
use Clouduxe\BillingModules\WhmcsCatalog\PricingError;
use Clouduxe\BillingModules\WhmcsCatalog\Quote;
use PHPUnit\Framework\TestCase;

final class PricingTest extends TestCase
{
    private const CURRENCIES = [
        ['id' => 1, 'code' => 'INR', 'rate' => '1.00000', 'default' => true],
        ['id' => 2, 'code' => 'USD', 'rate' => '0.01200', 'default' => false],
        ['id' => 3, 'code' => 'EUR', 'rate' => '0.00000', 'default' => false],
    ];

    private function inr(): PriceContext
    {
        return PriceContext::from('INR', 1, self::CURRENCIES);
    }

    public function testMoneyParsesAndWritesWithoutFloats(): void
    {
        $this->assertSame(129900, Money::parse('1299', 'INR'));
        $this->assertSame(129950, Money::parse('1299.5', 'INR'));
        $this->assertSame(129999, Money::parse(' 1299.99 ', 'INR'));
        foreach (['1,299.00', '12.999', '-5', '1e3', '12.', '.5', '', 'abc', '0x10'] as $bad) {
            $this->assertNull(Money::parse($bad, 'INR'), $bad);
        }
        $this->assertSame(1299, Money::parse('1299', 'JPY'));
        $this->assertNull(Money::parse('12.5', 'JPY'), 'no minor unit');
        $this->assertSame('1299.00', Money::toStored(129900, 'INR'));
        $this->assertSame('0.05', Money::toStored(5, 'USD'));
        $this->assertSame('INR 123,456.78', Money::show(12345678, 'INR'));
        $this->assertSame('USD -0.50', Money::show(-50, 'USD'));
        $this->assertSame(1299, Money::fromStored('12.99', 'USD'));
        $this->assertNull(Money::fromStored('-1.00', 'USD'), 'WHMCS marks a cycle that is off with -1.00');
        $this->assertSame(1300, Money::fromStored('12.995', 'USD'), 'extra decimals round half up');
    }

    public function testRoundHalfUpIsTheOneRule(): void
    {
        $this->assertSame(3, Money::divHalfUp(5, 2), '2.5 rounds up');
        $this->assertSame(2, Money::divHalfUp(9, 4), '2.25 rounds down');
        $this->assertSame(3, Money::divHalfUp(11, 4), '2.75 rounds up');
        $this->assertSame(0, Money::divHalfUp(0, 7));
        $this->expectException(\InvalidArgumentException::class);
        Money::divHalfUp(-1, 2);
    }

    public function testMarkupIsAPercentOfCostRoundedHalfUp(): void
    {
        $r = new PriceRule(PriceRule::MARKUP, 2500);
        $this->assertSame(125000, $r->apply(100000, 1, 'INR'), '25% of INR 1,000.00');
        // 12.5% of 0.99 is 0.12375: half up to 0.12, so 1.11.
        $this->assertSame(111, (new PriceRule(PriceRule::MARKUP, 1250))->apply(99, 1, 'USD'));
        // 50% of 0.05 is 0.025: exactly half, rounds up to 0.03.
        $this->assertSame(8, (new PriceRule(PriceRule::MARKUP, 5000))->apply(5, 1, 'USD'));
        $this->assertSame(100000, (new PriceRule(PriceRule::MARKUP, 0))->apply(100000, 1, 'INR'));
    }

    public function testFixedAmountIsPerMonthOfTheCycle(): void
    {
        $r = new PriceRule(PriceRule::FIXED, 0, 20000);
        $this->assertSame(120000, $r->apply(100000, 1, 'INR'));
        $this->assertSame(1100000 + 240000, $r->apply(1100000, 12, 'INR'));
    }

    public function testRoundingOnlyEverGoesUp(): void
    {
        $this->assertSame(1300, PriceRule::round(1230, PriceRule::ROUND_WHOLE, 'USD'));
        $this->assertSame(1300, PriceRule::round(1300, PriceRule::ROUND_WHOLE, 'USD'));
        $this->assertSame(1299, PriceRule::round(1230, PriceRule::ROUND_99, 'USD'));
        $this->assertSame(1299, PriceRule::round(1299, PriceRule::ROUND_99, 'USD'));
        $this->assertSame(1399, PriceRule::round(1300, PriceRule::ROUND_99, 'USD'));
        $this->assertSame(1230, PriceRule::round(1230, PriceRule::ROUND_NONE, 'USD'));
        $this->assertSame(1299, PriceRule::round(1299, PriceRule::ROUND_99, 'JPY'), 'no minor unit: left as it is');
        $r = new PriceRule(PriceRule::MARKUP, 1000, 0, PriceRule::ROUND_99);
        $this->assertSame(110099, $r->apply(100000, 1, 'INR'), '1100.00 goes up to 1100.99, never down to 1099.99');
        $this->assertStringContainsString('rounded up to .99', $r->describe('INR'));
        $this->assertStringNotContainsString('.99', $r->describe('JPY'), 'a currency with no decimals has no .99 to round to');
        $this->assertSame('10.00% markup on cost', (new PriceRule(PriceRule::MARKUP, 1000, 0, PriceRule::ROUND_WHOLE))->describe('JPY'));
    }

    public function testRuleFromFormInputIsStrict(): void
    {
        $r = PriceRule::fromInput(['mode' => 'markup', 'markup' => '12.5', 'rounding' => '99'], 'INR');
        $this->assertSame(1250, $r->percentBp);
        $this->assertSame('99', $r->rounding);
        $this->assertSame(250, PriceRule::fromInput(['mode' => 'fixed', 'fixed' => '2.50'], 'INR')->fixedPerMonth);
        foreach ([['mode' => 'markup', 'markup' => '-5'], ['mode' => 'markup', 'markup' => '12.345'], ['mode' => 'markup', 'markup' => '5000'], ['mode' => 'fixed', 'fixed' => '1,000'], ['mode' => 'bogus'], ['mode' => 'markup', 'markup' => '5', 'rounding' => 'down']] as $bad) {
            try {
                PriceRule::fromInput($bad, 'INR');
                $this->fail('accepted ' . json_encode($bad));
            } catch (PricingError $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertFalse(PriceRule::fromInput(['mode' => 'typed'], 'INR')->allowBelowCost);
        $this->assertTrue(PriceRule::fromInput(['mode' => 'typed', 'below_cost' => '1'], 'INR')->allowBelowCost);
    }

    public function testQuoteSplitsRegionsIntoBaseAndOptionExtras(): void
    {
        $costs = ['vps-4-mumbai' => [1 => 100000, 12 => 1100000], 'vps-4-sg' => [1 => 120000, 12 => 1300000]];
        $q = Quote::make('VPS 4', $costs, ['vps-4-mumbai' => 'Mumbai', 'vps-4-sg' => 'Singapore'], [1, 12], new PriceRule(PriceRule::MARKUP, 2000), $this->inr());
        $this->assertTrue($q->ok());
        $this->assertSame([1 => 120000, 12 => 1320000], $q->base, 'the cheapest region sets the product price');
        $this->assertSame([1 => 0, 12 => 0], $q->delta['vps-4-mumbai']);
        $this->assertSame([1 => 24000, 12 => 240000], $q->delta['vps-4-sg']);
        foreach ($q->lines as $l) {
            $this->assertSame($q->base[$l['months']] + $q->delta[$l['planId']][$l['months']], $l['sell'], 'a customer pays base plus the region extra');
            $this->assertSame(2000, $l['marginBp']);
        }
    }

    public function testCyclesWithoutAPriceInEveryRegionAreLeftOut(): void
    {
        $costs = ['a' => [1 => 100, 12 => 1000], 'b' => [1 => 100, 12 => null]];
        $q = Quote::make('X', $costs, ['a' => 'Mumbai', 'b' => 'Singapore'], [1, 12, 36], new PriceRule(PriceRule::MARKUP, 0), $this->inr());
        $this->assertSame([1], $q->cycles());
        $this->assertCount(2, $q->notes);
        $this->assertStringContainsString('Singapore', $q->notes[0]);
    }

    public function testTypedPricesBelowCostAreRefusedUnlessAllowed(): void
    {
        $costs = ['a' => [1 => 100000]];
        $refused = Quote::make('VPS 4', $costs, ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $this->inr(), [1 => '999.99']);
        $this->assertFalse($refused->ok());
        $this->assertStringContainsString('below your cost', $refused->problems[0]);
        $this->assertTrue($refused->lines[0]['below']);
        $this->assertSame(-1, $refused->lines[0]['sell'] - $refused->lines[0]['costInSell'], 'one paisa below cost');

        $allowed = Quote::make('VPS 4', $costs, ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED, 0, 0, PriceRule::ROUND_NONE, true), $this->inr(), [1 => '999.99']);
        $this->assertTrue($allowed->ok());
        $this->assertSame([1 => 99999], $allowed->base);

        $equal = Quote::make('VPS 4', $costs, ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $this->inr(), [1 => '1000']);
        $this->assertTrue($equal->ok(), 'a price equal to cost is not below it');
    }

    public function testTypedPricesMustBeTypedAndAboveZero(): void
    {
        $q = Quote::make('VPS 4', ['a' => [1 => 100, 12 => 1000]], ['a' => 'Mumbai'], [1, 12], new PriceRule(PriceRule::TYPED, 0, 0, PriceRule::ROUND_NONE, true), $this->inr(), [1 => '0', 12 => 'ten']);
        $this->assertFalse($q->ok());
        $this->assertStringContainsString('zero', implode(' ', $q->problems));
        $this->assertStringContainsString('12 months', implode(' ', $q->problems));
    }

    public function testAnotherCurrencyIsNeverConvertedForYou(): void
    {
        $usd = PriceContext::from('INR', 2, self::CURRENCIES);
        $this->assertFalse($usd->sameCurrency());
        try {
            Quote::make('VPS 4', ['a' => [1 => 100000]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::MARKUP, 2000), $usd);
            $this->fail('a markup in another currency must be refused');
        } catch (PricingError $e) {
            $this->assertStringContainsString('never converted', $e->getMessage());
            $this->assertStringContainsString('USD', $e->getMessage());
        }
        // INR 1,000.00 at WHMCS's rates (INR 1, USD 0.012) is USD 12.00: offered as a suggestion and used for the check.
        $this->assertSame(1200, $usd->costInSellCurrency(100000));
        $low = Quote::make('VPS 4', ['a' => [1 => 100000]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $usd, [1 => '11.99']);
        $this->assertFalse($low->ok());
        $this->assertStringContainsString('estimated from your WHMCS exchange rates', $low->problems[0]);
        $ok = Quote::make('VPS 4', ['a' => [1 => 100000]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $usd, [1 => '15']);
        $this->assertTrue($ok->ok());
        $this->assertSame([1 => 1500], $ok->base, 'typed prices are in the WHMCS currency, as typed');
    }

    public function testAConvertedCostIsRoundedUpSoNoPriceSlipsBelowIt(): void
    {
        $usd = PriceContext::from('INR', 2, self::CURRENCIES);
        // INR 1,000.40 is USD 12.0048: half up would say 12.00 and let a 12.00 price through below the true cost.
        $this->assertSame(1201, $usd->costInSellCurrency(100040));
        $this->assertSame(1201, $usd->costInSellCurrency(100001), 'any fraction rounds up');
        $this->assertSame(1200, $usd->costInSellCurrency(100000), 'an exact amount stays as it is');
        $this->assertSame(0, $usd->costInSellCurrency(0));
        $low = Quote::make('VPS 4', ['a' => [1 => 100040]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $usd, [1 => '12.00']);
        $this->assertFalse($low->ok(), 'USD 12.00 is below a cost of USD 12.0048');
        $ok = Quote::make('VPS 4', ['a' => [1 => 100040]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $usd, [1 => '12.01']);
        $this->assertTrue($ok->ok());
        $this->assertSame(3, Money::divUp(7, 3));
        $this->assertSame(2, Money::divUp(6, 3));
    }

    public function testWithNoRatePricesNeedTheHostsOwnCheck(): void
    {
        $eur = PriceContext::from('INR', 3, self::CURRENCIES);
        $this->assertFalse($eur->comparable(), 'a zero rate is no rate');
        $this->assertNull($eur->costInSellCurrency(100000));
        $q = Quote::make('VPS 4', ['a' => [1 => 100000]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED), $eur, [1 => '15']);
        $this->assertFalse($q->ok());
        $this->assertStringContainsString('I checked these prices cover my cost', $q->problems[0]);
        $checked = Quote::make('VPS 4', ['a' => [1 => 100000]], ['a' => 'Mumbai'], [1], new PriceRule(PriceRule::TYPED, 0, 0, PriceRule::ROUND_NONE, false, true), $eur, [1 => '15']);
        $this->assertTrue($checked->ok());
        $noCost = PriceContext::from('SGD', 2, self::CURRENCIES);
        $this->assertFalse($noCost->comparable(), 'a Clouduxe currency WHMCS does not have cannot be compared');
    }

    public function testMarginAndPercentForPeople(): void
    {
        $this->assertSame(2500, Money::marginBasisPoints(125000, 100000));
        $this->assertSame(-1000, Money::marginBasisPoints(90000, 100000));
        $this->assertNull(Money::marginBasisPoints(100, 0));
        $this->assertSame('12.50%', Money::showPercent(1250));
        $this->assertSame('-0.05%', Money::showPercent(-5));
    }
}
