<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\OrderSpec;

/**
 * Compares what each product made here sells for in WHMCS today with what Clouduxe charges you today. It reads the
 * live WHMCS prices (you may have changed them since), never only what was recorded at creation.
 *
 * It never changes a price by itself. Two actions do, each only for products the host ticks and after a preview:
 *  - reprice: applies the product's recorded markup or fixed amount again to today's costs;
 *  - hide sold out: hides a sold-out region's entry in the "Plan" option, or the whole product when every one of its
 *    plans is sold out.
 */
final class Sync
{
    public function __construct(private readonly Store $store)
    {
    }

    /**
     * One entry per recorded product of this WHMCS server.
     *
     * @return list<array{sizeKey: string, productId: int, name: string, exists: bool, hidden: bool, currency: string, sellCurrency: string, rule: ?PriceRule, lines: list<array>, below: bool, soldOut: bool, gone: bool, costChanged: bool, comparable: bool}>
     */
    public function report(Catalog $catalog, int $serverId): array
    {
        $out = [];
        $currencies = $this->store->currencies();
        foreach ($this->store->mappings() as $row) {
            if ((int) ($row['serverId'] ?? 0) !== $serverId) {
                continue;
            }
            $out[] = $this->entry($row, $catalog, $currencies);
        }
        return $out;
    }

    /** Counts for the cron's summary and the page's badges. @return array{products: int, below: int, soldOut: int, gone: int} */
    public static function summary(array $report): array
    {
        $s = ['products' => count($report), 'below' => 0, 'soldOut' => 0, 'gone' => 0];
        foreach ($report as $e) {
            $s['below'] += $e['below'] ? 1 : 0;
            $s['soldOut'] += $e['soldOut'] ? 1 : 0;
            $s['gone'] += $e['gone'] ? 1 : 0;
        }
        return $s;
    }

    /**
     * What "Apply my markup again" would do for the ticked products: the new prices from today's costs and the
     * product's recorded rule. A product priced by hand, in another currency, or with a plan Clouduxe no longer lists
     * is skipped with the reason.
     *
     * @param list<int> $productIds
     * @return list<array{productId: int, name: string, skip: ?string, lines: list<array>, base: array<int, int>, delta: array<string, array<int, int>>, currencyId: int, sellCurrency: string, cost: array}>
     */
    public function repricePreview(Catalog $catalog, int $serverId, array $productIds): array
    {
        $out = [];
        foreach ($this->report($catalog, $serverId) as $e) {
            if (!in_array($e['productId'], $productIds, true)) {
                continue;
            }
            $item = ['productId' => $e['productId'], 'name' => $e['name'], 'skip' => null, 'lines' => [], 'base' => [], 'delta' => [], 'currencyId' => (int) $e['currencyId'], 'sellCurrency' => $e['sellCurrency'], 'cost' => []];
            $rule = $e['rule'];
            if (!$e['exists']) {
                $item['skip'] = 'The product no longer exists in WHMCS.';
            } elseif ($rule === null || !$rule->computed()) {
                $item['skip'] = 'Its prices were typed by hand, so there is no markup to apply. Change them on the product\'s Pricing tab.';
            } elseif ($e['currency'] !== $e['sellCurrency']) {
                $item['skip'] = 'It is priced in ' . $e['sellCurrency'] . ' and your cost is in ' . $e['currency'] . ': prices are never converted for you. Change them on the product\'s Pricing tab.';
            } elseif ($e['gone']) {
                $item['skip'] = 'A plan of this product is no longer in your Clouduxe catalog. Check the product by hand.';
            } else {
                $costs = [];
                $labels = [];
                $cycles = [];
                foreach ($e['plans'] as $planId => $plan) {
                    $costs[$planId] = $plan['cycles'];
                    $labels[$planId] = Catalog::regionLabel($plan['region']);
                }
                foreach ($e['lines'] as $l) {
                    $cycles[$l['months']] = true;
                }
                $ctx = new PriceContext($e['currency'], $e['sellCurrency'], (int) $e['currencyId']);
                $quote = Quote::make($e['name'], $costs, $labels, array_keys($cycles), $rule, $ctx);
                if (!$quote->ok()) {
                    $item['skip'] = implode(' ', $quote->problems ?: ['Today\'s costs cannot be priced with this rule.']);
                } else {
                    $now = [];
                    foreach ($e['lines'] as $l) {
                        $now[$l['planId']][$l['months']] = $l['sell'];
                    }
                    foreach ($quote->lines as $l) {
                        $l['sellNow'] = $now[$l['planId']][$l['months']] ?? null;
                        $l['region'] = $labels[$l['planId']];
                        $item['lines'][] = $l;
                    }
                    $item['base'] = $quote->base;
                    $item['delta'] = $quote->delta;
                    $item['cost'] = $costs;
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Writes the new prices of a reprice preview (the product's own price and each region's extra), in the product's
     * WHMCS currency only, and records today's costs.
     *
     * @return list<array{level: string, text: string}>
     */
    public function applyReprice(array $preview, int $now): array
    {
        $messages = [];
        foreach ($preview as $item) {
            if ($item['skip'] !== null) {
                $messages[] = ['level' => 'info', 'text' => $item['name'] . ' (#' . $item['productId'] . ') was left as it is: ' . $item['skip']];
                continue;
            }
            $prices = array_fill_keys(OrderSpec::CYCLES, null);
            foreach ($item['base'] as $months => $minor) {
                $prices[$months] = Money::toStored($minor, $item['sellCurrency']);
            }
            // Cycles the product is not sold on stay as they are in WHMCS.
            $current = $this->store->productPricing($item['productId'], $item['currencyId']);
            foreach ($prices as $months => $v) {
                if ($v === null) {
                    $prices[$months] = $current[$months] ?? null;
                }
            }
            $this->store->setProductPricing($item['productId'], $item['currencyId'], $prices);
            foreach ($this->planSubs($item['productId']) as $planId => $sub) {
                if (!isset($item['delta'][$planId])) {
                    continue;
                }
                $delta = $this->store->subOptionPricing($sub['id'], $item['currencyId']);
                foreach ($item['delta'][$planId] as $months => $minor) {
                    $delta[$months] = Money::toStored($minor, $item['sellCurrency']);
                }
                $full = array_fill_keys(OrderSpec::CYCLES, '0.00');
                foreach ($delta as $months => $v) {
                    $full[$months] = $v ?? '0.00';
                }
                $this->store->setSubOptionPricing($sub['id'], $item['currencyId'], $full);
            }
            $row = $this->mappingFor($item['productId']);
            if ($row !== null) {
                $this->store->saveMapping($row['sizeKey'], ['cost' => $item['cost'], 'updatedAt' => $now]);
            }
            $messages[] = ['level' => 'success', 'text' => 'New prices saved for ' . $item['name'] . ' (#' . $item['productId'] . ').'];
        }
        return $messages;
    }

    /**
     * What "Hide sold-out plans" would do for the ticked products: which "Plan" entries to hide, and whether the whole
     * product is hidden (every plan sold out, or a product with a single plan).
     *
     * @param list<int> $productIds
     * @return list<array{productId: int, name: string, hideSubs: array<int, string>, hideProduct: bool}>
     */
    public function hidePreview(Catalog $catalog, int $serverId, array $productIds): array
    {
        $out = [];
        foreach ($this->report($catalog, $serverId) as $e) {
            if (!in_array($e['productId'], $productIds, true) || !$e['exists']) {
                continue;
            }
            $subs = $this->planSubs($e['productId']);
            $hide = [];
            $allOut = $e['plans'] !== [];
            foreach ($e['plans'] as $planId => $plan) {
                if ($plan['available']) {
                    $allOut = false;
                    continue;
                }
                if (isset($subs[$planId]) && !$subs[$planId]['hidden']) {
                    $hide[$subs[$planId]['id']] = Catalog::regionLabel($plan['region']);
                }
            }
            $hideProduct = $allOut && !$e['hidden'];
            if ($hide !== [] || $hideProduct) {
                $out[] = ['productId' => $e['productId'], 'name' => $e['name'], 'hideSubs' => $hide, 'hideProduct' => $hideProduct];
            }
        }
        return $out;
    }

    /** @return list<array{level: string, text: string}> */
    public function applyHide(array $preview): array
    {
        $messages = [];
        foreach ($preview as $item) {
            foreach (array_keys($item['hideSubs']) as $subId) {
                $this->store->setSubOptionHidden($subId, true);
            }
            if ($item['hideProduct']) {
                $this->store->setProductHidden($item['productId'], true);
            }
            $what = [];
            if ($item['hideSubs'] !== []) {
                $what[] = 'hid ' . implode(', ', $item['hideSubs']) . ' in its Plan option';
            }
            if ($item['hideProduct']) {
                $what[] = 'hid the product from the order form';
            }
            $messages[] = ['level' => 'success', 'text' => $item['name'] . ' (#' . $item['productId'] . '): ' . implode(' and ', $what) . '. Show them again in WHMCS when Clouduxe has stock.'];
        }
        return $messages;
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function entry(array $row, Catalog $catalog, array $currencies): array
    {
        $pid = (int) $row['productId'];
        $product = $this->store->product($pid);
        $currencyId = (int) ($row['currencyId'] ?? 0);
        $sellCode = '';
        foreach ($currencies as $c) {
            if ($c['id'] === $currencyId) {
                $sellCode = strtoupper($c['code']);
            }
        }
        $costCurrency = (string) ($row['currency'] ?? '');
        $ctx = $sellCode === '' ? null : PriceContext::from($costCurrency, $currencyId, $currencies);
        $recorded = is_array($row['cost'] ?? null) ? $row['cost'] : [];
        $e = [
            'sizeKey' => (string) $row['sizeKey'],
            'productId' => $pid,
            'name' => $product['name'] ?? ('#' . $pid),
            'exists' => $product !== null,
            'hidden' => (bool) ($product['hidden'] ?? false),
            'currency' => $costCurrency,
            'sellCurrency' => $sellCode,
            'currencyId' => $currencyId,
            'rule' => PriceRule::fromArray($row['rule'] ?? null),
            'plans' => [],
            'lines' => [],
            'below' => false,
            'soldOut' => false,
            'gone' => false,
            'costChanged' => false,
            'comparable' => $ctx !== null && $ctx->comparable(),
        ];
        $base = $product === null || $ctx === null ? [] : $this->store->productPricing($pid, $currencyId);
        $subs = $product === null ? [] : $this->planSubs($pid);
        foreach ((is_array($row['planIds'] ?? null) ? $row['planIds'] : []) as $planId) {
            $plan = $catalog->plan((string) $planId);
            if ($plan === null) {
                $e['gone'] = true;
                continue;
            }
            $e['plans'][$plan['id']] = $plan;
            if (!$plan['available']) {
                $e['soldOut'] = true;
            }
            $delta = isset($subs[$plan['id']]) && $ctx !== null ? $this->store->subOptionPricing($subs[$plan['id']]['id'], $currencyId) : [];
            foreach ($base as $months => $price) {
                $sell = $price === null || $ctx === null ? null : Money::fromStored($price, $ctx->sellCurrency);
                $cost = $plan['cycles'][$months] ?? null;
                if ($sell === null || $cost === null) {
                    continue;
                }
                $sell += Money::fromStored($delta[$months] ?? '0', $ctx->sellCurrency) ?? 0;
                $inSell = $ctx->costInSellCurrency($cost);
                $then = $recorded[$plan['id']][$months] ?? null;
                $line = [
                    'planId' => $plan['id'],
                    'region' => Catalog::regionLabel($plan['region']),
                    'months' => (int) $months,
                    'cost' => $cost,
                    'costThen' => is_int($then) ? $then : null,
                    'costInSell' => $inSell,
                    'sell' => $sell,
                    'marginBp' => $inSell === null ? null : Money::marginBasisPoints($sell, $inSell),
                    'below' => $inSell !== null && $sell < $inSell,
                    'soldOut' => !$plan['available'],
                    'subHidden' => (bool) ($subs[$plan['id']]['hidden'] ?? false),
                ];
                $e['below'] = $e['below'] || $line['below'];
                $e['costChanged'] = $e['costChanged'] || ($line['costThen'] !== null && $line['costThen'] !== $cost);
                $e['lines'][] = $line;
            }
        }
        return $e;
    }

    /** @return array<string, array{id: int, hidden: bool}> plan id => its entry in the product's "Plan" option */
    private function planSubs(int $productId): array
    {
        $gid = $this->store->configGroup($productId);
        $option = $gid === null ? null : $this->store->option($gid, Builder::PLAN_OPTION);
        if ($option === null) {
            return [];
        }
        $out = [];
        foreach ($this->store->subOptions($option) as $sub) {
            $out[$sub['value']] = ['id' => $sub['id'], 'hidden' => $sub['hidden']];
        }
        return $out;
    }

    private function mappingFor(int $productId): ?array
    {
        foreach ($this->store->mappings() as $row) {
            if ((int) $row['productId'] === $productId) {
                return $row;
            }
        }
        return null;
    }
}
