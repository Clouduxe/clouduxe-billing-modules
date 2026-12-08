<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\OrderSpec;

/**
 * Compares what each product made here sells for in WHMCS today with what Clouduxe charges you today. It reads the
 * live WHMCS prices (you may have changed them since), never only what was recorded at creation, in every WHMCS
 * currency the product is on: a currency other than your Clouduxe one is compared through your WHMCS exchange rates.
 *
 * It never changes a price by itself. Three actions change something, each only for products the host ticks and after
 * a preview:
 *  - reprice: applies the product's recorded markup or fixed amount again to today's costs;
 *  - hide sold out: hides a sold-out region's entry in the "Plan" option, or the whole product (hidden, stock control
 *    on with none in stock) when every one of its plans is sold out, remembering what it changed;
 *  - show back in stock: undoes exactly that for plans Clouduxe has in stock again.
 */
final class Sync
{
    public function __construct(private readonly Store $store)
    {
    }

    /**
     * One entry per recorded product of this WHMCS server.
     *
     *  - currency is the currency Clouduxe prices the product's plans in today, builtCurrency the one recorded when it
     *    was made; currencyMoved is true when they differ (the product cannot be repriced, only rebuilt);
     *  - unpriced lists every cycle the product sells on that Clouduxe has no price for, never dropped;
     *  - unmanaged lists entries of the product's "Plan" option that this addon did not add: never repriced here, and
     *    in the below-cost check when Clouduxe still lists them (their lines carry unmanaged: true).
     *
     * @return list<array{sizeKey: string, productId: int, name: string, exists: bool, hidden: bool, currency: string, builtCurrency: string, currencyMoved: bool, sellCurrency: string, rule: ?PriceRule, lines: list<array>, unpriced: list<array>, unmanaged: list<array{value: string, label: string, listed: bool}>, below: bool, soldOut: bool, gone: bool, costChanged: bool, comparable: bool, currencies: list<string>}>
     */
    public function report(Catalog $catalog, int $serverId): array
    {
        $out = [];
        $currencies = $this->store->currencies();
        foreach ($this->store->mappings($serverId) as $row) {
            $out[] = $this->entry($row, $catalog, $currencies);
        }
        return $out;
    }

    /** The cache name of the daily check's counts for one server. */
    public static function reportKey(int $serverId): string
    {
        return 'sync:' . $serverId;
    }

    /**
     * Counts for the cron's summary and the page's badges, each the number of products with that flag.
     *
     * @return array{products: int, below: int, soldOut: int, gone: int, currencyMoved: int, unpriced: int}
     */
    public static function summary(array $report): array
    {
        $s = ['products' => count($report), 'below' => 0, 'soldOut' => 0, 'gone' => 0, 'currencyMoved' => 0, 'unpriced' => 0];
        foreach ($report as $e) {
            $s['below'] += $e['below'] ? 1 : 0;
            $s['soldOut'] += $e['soldOut'] ? 1 : 0;
            $s['gone'] += $e['gone'] ? 1 : 0;
            $s['currencyMoved'] += $e['currencyMoved'] ? 1 : 0;
            $s['unpriced'] += $e['unpriced'] !== [] ? 1 : 0;
        }
        return $s;
    }

    /** The words for a product whose Clouduxe price moved to another currency since it was made. */
    public static function movedText(string $now, string $built): string
    {
        return 'The Clouduxe price is now in ' . $now . ', and this product was built in ' . $built . ', so its markup cannot be applied again. '
            . 'Rebuild it: choose this size again on Setup and catalog and tick "Update prices on products that already exist" (with "Type my prices" if the product is not priced in '
            . $now . ', as a markup is never converted for you), or set its prices by hand.';
    }

    /**
     * What "Apply my markup again" would do for the ticked products: the new prices from today's costs and the
     * product's recorded rule. A product priced by hand, in another currency, whose Clouduxe price moved to another
     * currency, with a plan Clouduxe no longer lists, or with Plan entries this addon did not add is skipped with the
     * reason. A cycle the product sells on that Clouduxe has no price for keeps its price, and the preview says so.
     *
     * @param list<int> $productIds
     * @return list<array{productId: int, name: string, skip: ?string, notes: list<string>, lines: list<array>, base: array<int, int>, delta: array<string, array<int, int>>, currencyId: int, sellCurrency: string, cost: array}>
     */
    public function repricePreview(Catalog $catalog, int $serverId, array $productIds): array
    {
        $out = [];
        foreach ($this->report($catalog, $serverId) as $e) {
            if (!in_array($e['productId'], $productIds, true)) {
                continue;
            }
            $item = ['productId' => $e['productId'], 'sizeKey' => $e['sizeKey'], 'name' => $e['name'], 'skip' => null, 'notes' => [], 'lines' => [], 'base' => [], 'delta' => [], 'currencyId' => (int) $e['currencyId'], 'sellCurrency' => $e['sellCurrency'], 'cost' => []];
            // Only the product's own currency is priced again; lines in other currencies are left as they are.
            $mine = static fn (array $l): bool => $l['currencyId'] === (int) $e['currencyId'] && empty($l['unmanaged']);
            $own = array_values(array_filter($e['lines'], $mine));
            $rule = $e['rule'];
            if (!$e['exists']) {
                $item['skip'] = 'The product no longer exists in WHMCS.';
            } elseif ($e['currencyMoved']) {
                $item['skip'] = self::movedText($e['currency'], $e['builtCurrency']);
            } elseif ($e['unmanaged'] !== []) {
                $item['skip'] = 'Its Plan option has entries this addon did not add (' . implode(', ', array_map(static fn (array $u): string => $u['label'], $e['unmanaged']))
                    . '), and a new product price would change what customers pay for them too. Choose this size again on Setup and catalog and tick "Update prices on products that already exist", or change its prices by hand.';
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
                // Every cycle the product sells on, priced by Clouduxe or not: Quote leaves out (with a note) a cycle
                // Clouduxe has no price for, so it keeps its price now.
                foreach (array_merge($own, array_filter($e['unpriced'], $mine)) as $l) {
                    $cycles[$l['months']] = true;
                }
                $ctx = new PriceContext($e['currency'], $e['sellCurrency'], (int) $e['currencyId']);
                $quote = Quote::make($e['name'], $costs, $labels, array_keys($cycles), $rule, $ctx);
                if (!$quote->ok()) {
                    $item['skip'] = implode(' ', $quote->problems ?: ['Today\'s costs cannot be priced with this rule.']);
                } else {
                    $item['notes'] = array_map(static fn (string $n): string => $n . ' Its price there stays as it is.', $quote->notes);
                    $now = [];
                    foreach ($own as $l) {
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
    public function applyReprice(array $preview, int $serverId, int $now): array
    {
        $messages = [];
        foreach ($preview as $item) {
            if ($item['skip'] !== null) {
                $messages[] = ['level' => 'info', 'text' => $item['name'] . ' (#' . $item['productId'] . ') was left as it is: ' . $item['skip']];
                continue;
            }
            try {
                // One transaction per product: its own price and every region's extra change together, or not at all.
                $this->store->transaction(fn () => $this->writeReprice($item, $serverId, $now));
            } catch (\Throwable $e) {
                $why = $e instanceof PricingError ? rtrim($e->getMessage(), '.') : 'WHMCS refused a change (' . get_class($e) . ')';
                $tail = $this->store->nonTransactionalTables() === [] ? 'Its prices are as they were; try again.' : Builder::PARTIAL . ' below, then try again.';
                $messages[] = ['level' => 'danger', 'text' => 'New prices for ' . $item['name'] . ' (#' . $item['productId'] . ') were not saved: ' . $why . '. ' . $tail];
                continue;
            }
            $messages[] = ['level' => 'success', 'text' => 'New prices saved for ' . $item['name'] . ' (#' . $item['productId'] . ').'];
        }
        return $messages;
    }

    /** One product of a reprice preview: its own price, each region's extra, and today's costs on its row. */
    private function writeReprice(array $item, int $serverId, int $now): void
    {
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
        $row = $this->store->mapping($serverId, $item['sizeKey']);
        if ($row !== null && (int) $row['productId'] === $item['productId']) {
            $this->store->saveMapping($serverId, $item['sizeKey'], ['cost' => $item['cost'], 'updatedAt' => $now]);
        }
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
            // A Plan entry this addon did not add may still be in stock: the whole product is never hidden then.
            $allOut = $e['plans'] !== [] && $e['unmanaged'] === [];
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
                $out[] = ['productId' => $e['productId'], 'sizeKey' => $e['sizeKey'], 'name' => $e['name'], 'hideSubs' => $hide, 'hideProduct' => $hideProduct];
            }
        }
        return $out;
    }

    /**
     * Hides what a hide preview lists. A whole product is hidden and gets stock control on with none in stock, so it
     * cannot be ordered even by a direct link. What it was before is remembered on the product's row (only the first
     * time, so a second hide never remembers this addon's own values), for "Show plans back in stock".
     *
     * @return list<array{level: string, text: string}>
     */
    public function applyHide(array $preview, int $serverId): array
    {
        $messages = [];
        foreach ($preview as $item) {
            try {
                $this->store->transaction(function () use ($item, $serverId): void {
                    $held = $this->held($serverId, $item);
                    foreach (array_keys($item['hideSubs']) as $subId) {
                        $this->store->setSubOptionHidden($subId, true);
                        $held['subs'][] = (int) $subId;
                    }
                    if ($item['hideProduct']) {
                        $before = $this->store->product($item['productId']);
                        if ($before !== null && !isset($held['product'])) {
                            $held['product'] = ['hidden' => $before['hidden'], 'stockControl' => $before['stockControl'], 'qty' => $before['qty']];
                        }
                        $this->store->setProductHidden($item['productId'], true);
                        $this->store->setProductStock($item['productId'], true, 0);
                    }
                    $held['subs'] = array_values(array_unique($held['subs']));
                    $this->store->saveMapping($serverId, $item['sizeKey'], ['held' => $held]);
                });
            } catch (\Throwable $e) {
                // One product's failure never hides what was done for the others.
                $messages[] = ['level' => 'danger', 'text' => $item['name'] . ' (#' . $item['productId'] . '): hiding stopped with an unexpected error (' . get_class($e) . '). Check it below before you try again.'];
                continue;
            }
            $what = [];
            if ($item['hideSubs'] !== []) {
                $what[] = 'hid ' . implode(', ', $item['hideSubs']) . ' in its Plan option';
            }
            if ($item['hideProduct']) {
                $what[] = 'hid the product and set its stock to none, so it cannot be ordered';
            }
            $messages[] = ['level' => 'success', 'text' => $item['name'] . ' (#' . $item['productId'] . '): ' . implode(' and ', $what) . '. Use "Show plans back in stock" when Clouduxe has stock again.'];
        }
        return $messages;
    }

    /**
     * What "Show plans back in stock" would do for the ticked products: undo what "Hide sold-out plans" did, for
     * plans Clouduxe has in stock again. A Plan entry it hid is shown again when its plan is available. A product it
     * hid gets back its hidden flag, stock control and quantity from before, once any of its plans is available; a
     * value the host changed since (no longer what hiding set) is left as the host set it.
     *
     * @param list<int> $productIds
     * @return list<array{productId: int, sizeKey: string, name: string, showSubs: array<int, string>, restoreProduct: ?array{hidden: ?bool, stockControl: ?bool, qty: ?int}, notes: list<string>}>
     */
    public function restorePreview(Catalog $catalog, int $serverId, array $productIds): array
    {
        $out = [];
        foreach ($this->report($catalog, $serverId) as $e) {
            if (!in_array($e['productId'], $productIds, true) || !$e['exists']) {
                continue;
            }
            $row = $this->store->mapping($serverId, $e['sizeKey']);
            $held = self::heldOf($row);
            if ($held['subs'] === [] && !isset($held['product'])) {
                continue;
            }
            $byId = [];
            foreach ($this->planSubs($e['productId']) as $value => $sub) {
                $byId[$sub['id']] = ['value' => (string) $value] + $sub;
            }
            $item = ['productId' => $e['productId'], 'sizeKey' => $e['sizeKey'], 'name' => $e['name'], 'showSubs' => [], 'restoreProduct' => null, 'notes' => []];
            foreach ($held['subs'] as $subId) {
                $sub = $byId[$subId] ?? null;
                $plan = $sub === null ? null : ($e['plans'][$sub['value']] ?? null);
                if ($sub !== null && $sub['hidden'] && $plan !== null && $plan['available']) {
                    $item['showSubs'][$subId] = Catalog::regionLabel($plan['region']);
                }
            }
            if (isset($held['product'])) {
                $inStock = array_filter($e['plans'], static fn (array $p): bool => $p['available']) !== [];
                $now = $this->store->product($e['productId']);
                if (!$inStock) {
                    $item['notes'][] = 'Every plan of the product is still sold out, so it stays hidden.';
                } elseif ($now !== null) {
                    $was = $held['product'];
                    // Only what hiding set and nobody changed since goes back.
                    $restore = [
                        'hidden' => $now['hidden'] ? (bool) ($was['hidden'] ?? false) : null,
                        'stockControl' => $now['stockControl'] && $now['qty'] === 0 ? (bool) ($was['stockControl'] ?? false) : null,
                        'qty' => $now['stockControl'] && $now['qty'] === 0 ? (int) ($was['qty'] ?? 0) : null,
                    ];
                    $item['restoreProduct'] = $restore;
                    if ($restore['hidden'] === null || $restore['stockControl'] === null) {
                        $item['notes'][] = 'Some of the product\'s settings were changed in WHMCS since it was hidden: those stay as they are.';
                    }
                }
            }
            if ($item['showSubs'] !== [] || $item['restoreProduct'] !== null || $item['notes'] !== []) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @return list<array{level: string, text: string}> */
    public function applyRestore(array $preview, int $serverId): array
    {
        $messages = [];
        foreach ($preview as $item) {
            if ($item['showSubs'] === [] && $item['restoreProduct'] === null) {
                continue;
            }
            try {
                $this->store->transaction(function () use ($item, $serverId): void {
                    $held = $this->held($serverId, $item);
                    foreach (array_keys($item['showSubs']) as $subId) {
                        $this->store->setSubOptionHidden($subId, false);
                    }
                    $held['subs'] = array_values(array_diff($held['subs'], array_map('intval', array_keys($item['showSubs']))));
                    $r = $item['restoreProduct'];
                    if ($r !== null) {
                        if ($r['hidden'] !== null) {
                            $this->store->setProductHidden($item['productId'], $r['hidden']);
                        }
                        if ($r['stockControl'] !== null) {
                            $this->store->setProductStock($item['productId'], $r['stockControl'], (int) $r['qty']);
                        }
                        unset($held['product']);
                    }
                    $this->store->saveMapping($serverId, $item['sizeKey'], ['held' => $held]);
                });
            } catch (\Throwable $e) {
                $messages[] = ['level' => 'danger', 'text' => $item['name'] . ' (#' . $item['productId'] . '): showing it again stopped with an unexpected error (' . get_class($e) . '). Check it below before you try again.'];
                continue;
            }
            $what = [];
            if ($item['showSubs'] !== []) {
                $what[] = 'showed ' . implode(', ', $item['showSubs']) . ' in its Plan option again';
            }
            if ($item['restoreProduct'] !== null) {
                $what[] = 'put the product\'s visibility and stock back as they were before it was hidden';
            }
            $messages[] = ['level' => 'success', 'text' => $item['name'] . ' (#' . $item['productId'] . '): ' . implode(' and ', $what) . '.'];
        }
        return $messages;
    }

    /** What hiding changed on a product's row, read fresh. @return array{subs: list<int>, product?: array} */
    private function held(int $serverId, array $item): array
    {
        return self::heldOf($this->store->mapping($serverId, $item['sizeKey']));
    }

    /** @return array{subs: list<int>, product?: array} */
    private static function heldOf(?array $row): array
    {
        $held = is_array($row['held'] ?? null) ? $row['held'] : [];
        $out = ['subs' => array_values(array_map('intval', is_array($held['subs'] ?? null) ? $held['subs'] : []))];
        if (is_array($held['product'] ?? null)) {
            $out['product'] = $held['product'];
        }
        return $out;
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
        $planIds = array_values(array_map('strval', is_array($row['planIds'] ?? null) ? $row['planIds'] : []));
        // The costs are read in the currency Clouduxe prices these plans in today, never assumed to be the one recorded
        // when the product was made: a cost in INR read as USD would hide a price below cost.
        $builtIn = strtoupper((string) ($row['currency'] ?? ''));
        $today = null;
        foreach ($planIds as $planId) {
            $today ??= $catalog->plan($planId)['currency'] ?? null;
        }
        $costCurrency = $today ?? $builtIn;
        $moved = $today !== null && $builtIn !== '' && $today !== $builtIn;
        // The costs recorded at creation are in the old currency: never compared with today's.
        $recorded = !$moved && is_array($row['cost'] ?? null) ? $row['cost'] : [];
        $held = self::heldOf($row);
        // Every WHMCS currency the product is on today: the one it was made in, and any the host switched on since.
        $priced = [];
        foreach ($product === null ? [] : $currencies as $c) {
            $base = $this->store->productPricing($pid, $c['id']);
            if (array_filter($base, static fn (?string $v): bool => $v !== null) !== [] || $c['id'] === $currencyId) {
                $priced[] = ['ctx' => PriceContext::from($costCurrency, $c['id'], $currencies), 'base' => $base];
            }
        }
        $e = [
            'sizeKey' => (string) $row['sizeKey'],
            'productId' => $pid,
            'name' => $product['name'] ?? ('#' . $pid),
            'exists' => $product !== null,
            'hidden' => (bool) ($product['hidden'] ?? false),
            'currency' => $costCurrency,
            'builtCurrency' => $builtIn,
            'currencyMoved' => $moved,
            'sellCurrency' => $sellCode,
            'currencyId' => $currencyId,
            'rule' => PriceRule::fromArray($row['rule'] ?? null),
            'plans' => [],
            'lines' => [],
            'unpriced' => [],
            'unmanaged' => [],
            // Something "Hide sold-out plans" hid here that "Show plans back in stock" can undo.
            'held' => $held['subs'] !== [] || isset($held['product']),
            'below' => false,
            'soldOut' => false,
            'gone' => false,
            'costChanged' => false,
            'comparable' => $priced !== [] && array_filter($priced, static fn (array $x): bool => !$x['ctx']->comparable()) === [],
            'currencies' => array_map(static fn (array $x): string => $x['ctx']->sellCurrency, $priced),
        ];
        $subs = $product === null ? [] : $this->planSubs($pid);
        foreach ($planIds as $planId) {
            $plan = $catalog->plan($planId);
            if ($plan === null) {
                $e['gone'] = true;
                continue;
            }
            $e['plans'][$plan['id']] = $plan;
            if (!$plan['available']) {
                $e['soldOut'] = true;
            }
            $this->lines($e, $plan, $priced, $subs, $recorded, false);
        }
        // Entries of the Plan option this addon never added (a host's own): reported, never repriced, and checked
        // against their cost when Clouduxe still lists them.
        foreach ($subs as $value => $sub) {
            if (in_array((string) $value, $planIds, true)) {
                continue;
            }
            $plan = $catalog->plan((string) $value);
            $e['unmanaged'][] = ['value' => (string) $value, 'label' => $sub['label'], 'listed' => $plan !== null];
            if ($plan !== null) {
                $this->lines($e, $plan, $priced, $subs, [], true);
            }
        }
        return $e;
    }

    /**
     * The lines of one plan in every currency the product is on: what customers pay for that region (the product's
     * price plus the region's extra) against today's cost. A cycle sold with no Clouduxe price goes in 'unpriced'.
     */
    private function lines(array &$e, array $plan, array $priced, array $subs, array $recorded, bool $unmanaged): void
    {
        foreach ($priced as $x) {
            $ctx = $x['ctx'];
            $delta = isset($subs[$plan['id']]) ? $this->store->subOptionPricing($subs[$plan['id']]['id'], $ctx->sellCurrencyId) : [];
            foreach ($x['base'] as $months => $price) {
                $sell = $price === null ? null : Money::fromStored($price, $ctx->sellCurrency);
                if ($sell === null) {
                    continue;
                }
                $sell += Money::fromStored($delta[$months] ?? '0', $ctx->sellCurrency) ?? 0;
                $cost = $plan['cycles'][$months] ?? null;
                $where = [
                    'planId' => $plan['id'],
                    'region' => $unmanaged ? ($subs[$plan['id']]['label'] ?? $plan['id']) : Catalog::regionLabel($plan['region']),
                    'months' => (int) $months,
                    'currencyId' => $ctx->sellCurrencyId,
                    'currency' => $ctx->sellCurrency,
                    'sell' => $sell,
                    'unmanaged' => $unmanaged,
                ];
                if ($cost === null) {
                    // Sold on this cycle, but Clouduxe has no price for it: shown, never dropped.
                    $e['unpriced'][] = $where;
                    continue;
                }
                $inSell = $ctx->costInSellCurrency($cost);
                $then = $recorded[$plan['id']][$months] ?? null;
                $line = $where + [
                    'cost' => $cost,
                    'costThen' => is_int($then) ? $then : null,
                    'costInSell' => $inSell,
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
    }

    /** @return array<string, array{id: int, label: string, hidden: bool}> plan id => its entry in the product's "Plan" option */
    private function planSubs(int $productId): array
    {
        $gid = $this->store->configGroup($productId);
        $option = $gid === null ? null : $this->store->option($gid, Builder::PLAN_OPTION);
        if ($option === null) {
            return [];
        }
        $out = [];
        foreach ($this->store->subOptions($option) as $sub) {
            $out[$sub['value']] = ['id' => $sub['id'], 'label' => $sub['label'], 'hidden' => $sub['hidden']];
        }
        return $out;
    }
}
