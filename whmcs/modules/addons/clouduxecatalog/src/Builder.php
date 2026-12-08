<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;

/**
 * Turns a host's choices into WHMCS products, the same way the README's manual steps make them by hand:
 *  - one product per size and WHMCS server, of type Server (Other for a proxy), with module Clouduxe, the server group,
 *    the size's default plan, the first chosen OS, and the billing cycle "match the service";
 *  - a configurable option group with an option "Plan" (one "plan id|Region" entry per region) and an option
 *    "Operating System" (one "image id|Name" entry per chosen image);
 *  - the prices, in the chosen WHMCS currency; every other WHMCS currency gets the product's cycles off (-1.00, WHMCS's
 *    "not offered"), never 0.00, so nothing is ever free by accident.
 *
 * Every product is recorded in mod_clouduxe_catalog under its server and size, with its plan ids and the cost when it
 * was made. Running Create again never makes a second product: it adds what is missing (new regions, new images) and
 * changes the prices only when the host asks for that.
 *
 * What customers pay is worked out in full at preview time, from the live WHMCS prices of a product that exists, and
 * is part of the preview's fingerprint: Create writes exactly what the preview showed, or nothing.
 *
 * A new product cannot be ordered until it is complete: WHMCS makes it hidden, retired, out of stock and with every
 * cycle off. Its options and fields are written first, its prices last, then it is opened for orders, and only then is
 * it marked complete. A run that stops part way leaves it closed; the next run finishes it.
 */
final class Builder
{
    /** WHMCS's own words for the billing cycle setting the module reads ("match the service's cycle"). */
    public const CYCLE_MATCH = 'match';

    /** How long a request is taken to be still at work on a size it claimed or locked, in seconds. */
    public const CLAIM_SECONDS = 600;

    /**
     * The product setting (configoptionN) that carries a new product's claim marker until it is opened. The server
     * module declares and reads configoption1 to 8 (all in use), so the marker goes in one it never declares or reads.
     */
    public const MARKER_SETTING = 24;

    public const PLAN_OPTION = 'Plan';
    public const OS_OPTION = 'Operating System';

    public const NEW = 'new';
    public const FINISH = 'finish';
    public const UPDATE = 'update';

    public function __construct(private readonly Store $store, private readonly CatalogReader $reader, private readonly int $serverId)
    {
    }

    /**
     * Checks the selection against the catalog and WHMCS, and prices every product. Throws PricingError for a choice
     * that makes the whole request unusable; a product's own problems are in its 'problems'.
     *
     * @return array{products: list<array>, context: PriceContext, rule: PriceRule, group: array{id: int, name: string}, serverGroup: array{id: int, name: string}, fingerprint: string}
     */
    public function prepare(Selection $s, Catalog $catalog, ?string $billingCurrency = null): array
    {
        $currency = $billingCurrency ?? $catalog->currency();
        if ($currency === null) {
            throw new PricingError('Clouduxe does not know your billing currency yet, so there are no costs to price from. Add a billing address in the Clouduxe panel, then reload this page.');
        }
        if ($s->regions === [] || array_sum(array_map('count', $s->regions)) === 0) {
            throw new PricingError('Tick at least one size or plan to sell.');
        }
        $cycles = array_values(array_intersect($s->cycles, OrderSpec::CYCLES));
        if ($cycles === []) {
            throw new PricingError('Tick at least one billing cycle to offer.');
        }
        $currencies = $this->store->currencies();
        $ctx = PriceContext::from($currency, $s->currencyId, $currencies);
        $rule = PriceRule::fromInput($s->rule, $currency);
        if (!$ctx->sameCurrency() && $rule->computed()) {
            throw new PricingError('Your products are priced in ' . $ctx->sellCurrency . ' in WHMCS, but Clouduxe bills you in ' . $ctx->costCurrency . '. Prices are never converted for you: choose "Type my prices" and enter ' . $ctx->sellCurrency . ' prices.');
        }
        $group = $this->group($s);
        $serverGroup = $this->serverGroup($s);

        $products = [];
        foreach ($s->regions as $sizeKey => $planIds) {
            if ($planIds === []) {
                continue;
            }
            $size = $catalog->size($sizeKey);
            if ($size === null) {
                throw new PricingError('A size you picked is no longer in your Clouduxe catalog. Reload the catalog and pick again.');
            }
            $products[] = $this->product($size, $planIds, $s, $cycles, $rule, $ctx, $currencies);
        }
        // Every image posted must be one Clouduxe offers for at least one of the chosen servers (a proxy has none).
        $servers = array_filter($products, static fn (array $p): bool => !$p['proxy']);
        $known = array_merge([], ...array_map(static fn (array $p): array => $p['knownImages'], $servers));
        if ($servers !== [] && array_diff($s->images, $known) !== []) {
            throw new PricingError('An operating system you picked is not offered by Clouduxe for these plans. Pick again from the list.');
        }
        return [
            'products' => $products,
            'context' => $ctx,
            'rule' => $rule,
            'group' => $group,
            'serverGroup' => $serverGroup,
            'fingerprint' => self::fingerprint($products, $ctx),
        ];
    }

    /** Whether every product can be written as previewed. */
    public static function ready(array $prepared): bool
    {
        foreach ($prepared['products'] as $p) {
            if ($p['problems'] !== []) {
                return false;
            }
        }
        return $prepared['products'] !== [];
    }

    /**
     * Creates or updates every product of a prepared selection, after ready() said yes. Answers one message per
     * product.
     *
     * @return list<array{level: string, text: string}>
     */
    public function apply(array $prepared, Selection $s, int $now): array
    {
        $messages = [];
        $resolved = ['group' => $prepared['group']['id'], 'serverGroup' => $prepared['serverGroup']['id']];
        $groupsRefused = null;
        if (in_array(self::NEW, array_column($prepared['products'], 'mode'), true)) {
            // Both groups are found or made once, before any size is claimed, each under its own claim row.
            try {
                $groupsRefused = $this->resolveGroups($prepared, $now, $resolved);
            } catch (\Throwable $e) {
                $groupsRefused = 'the product group or server group could not be looked up (' . get_class($e) . '). Reload this page and run Create again; nothing is made twice.';
            }
        }
        foreach ($prepared['products'] as $p) {
            if ($p['mode'] === self::NEW && $groupsRefused !== null) {
                $messages[] = ['level' => 'warning', 'text' => $p['name'] . ' was not created: ' . $groupsRefused];
                continue;
            }
            try {
                $messages[] = match ($p['mode']) {
                    self::NEW => $this->create($p, $prepared, $now, $resolved),
                    self::FINISH => $this->locked($p, $now, fn (): array => $this->finish((int) $p['existing']['productId'], $p, $prepared, $now, 'Finished setting up ' . $p['name'] . ' (product #' . $p['existing']['productId'] . '), which an earlier Create left half done.')),
                    default => $this->locked($p, $now, fn (): array => $this->update($p, $prepared, $s, $now)),
                };
            } catch (PricingError $e) {
                $messages[] = ['level' => 'danger', 'text' => $p['name'] . ': ' . $e->getMessage()];
            } catch (\Throwable $e) {
                // One product's failure never hides what was done for the others: each keeps its own message.
                $messages[] = ['level' => 'danger', 'text' => $p['name'] . ' stopped with an unexpected error (' . get_class($e) . '). '
                    . ($p['mode'] === self::NEW ? 'It may have been made in part, still hidden and not for sale. ' : 'Some of its changes may have been saved. ')
                    . 'Open Sync to check it, then run Create again: it never makes a second product.'];
            }
        }
        return $messages;
    }

    /** What a failed write says when the WHMCS tables cannot undo it (see Store::nonTransactionalTables()). */
    public const PARTIAL = 'Your WHMCS tables cannot undo a write that stops part way, so some of its prices may have been saved and others not. Open Sync to check it';

    /** Whether a failed transaction() leaves nothing behind on this install. */
    private function atomic(): bool
    {
        return $this->store->nonTransactionalTables() === [];
    }

    /**
     * A hash of everything a preview showed: the costs, the live WHMCS prices it read and the prices it would write.
     * Create refuses when the live state no longer gives the same hash.
     */
    public static function fingerprint(array $products, PriceContext $ctx): string
    {
        $facts = [$ctx->costCurrency, $ctx->sellCurrency, $ctx->sellCurrencyId, $ctx->costRate, $ctx->sellRate];
        foreach ($products as $p) {
            $facts[] = [$p['sizeKey'], $p['mode'], $p['existing']['productId'] ?? 0, $p['costs'], $p['base'], $p['subs'], $p['writeBase'], $p['images'], $p['profile'], $p['ports'], $p['keptCurrencies']];
        }
        return hash('sha256', (string) json_encode($facts));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Preview: what each product will be and what its customers will pay

    private function product(array $size, array $planIds, Selection $s, array $cycles, PriceRule $rule, PriceContext $ctx, array $currencies): array
    {
        $chosen = [];
        foreach ($size['plans'] as $region => $plan) {
            if (in_array($plan['id'], $planIds, true)) {
                $chosen[(string) $region] = $plan;
            }
        }
        if (count($chosen) !== count(array_unique($planIds))) {
            throw new PricingError('A plan you picked for ' . $size['name'] . ' is no longer in your Clouduxe catalog. Reload the catalog and pick again.');
        }
        $name = Catalog::plainText($size['name']);
        $p = [
            'sizeKey' => $size['key'],
            'type' => $size['type'],
            'name' => $name !== '' ? $name : $size['key'],
            'description' => Catalog::plainText($size['description']),
            'proxy' => $size['type'] === 'proxy',
            'sizePlanIds' => array_values(array_map(static fn (array $plan): string => $plan['id'], $size['plans'])),
            'problems' => [],
            'warnings' => [],
            'notes' => [],
            'images' => [],
            'knownImages' => [],
            'profile' => '',
            'ports' => '',
            'keptCurrencies' => [],
        ];
        foreach ($chosen as $region => $plan) {
            if (!$p['proxy'] && $region === '') {
                $p['problems'][] = $p['name'] . ': Clouduxe names no region this page can use for ' . $plan['id'] . ', so it cannot be sold from here. Set it up by hand if you need it.';
            }
            if (!$plan['available']) {
                $p['warnings'][] = Catalog::regionLabel($region) . ' is sold out right now: an order for it fails until it is back. Untick it, or hide it later from Sync.';
            }
        }
        $this->orderForm($p, $chosen, $s, $size);

        $planOrder = array_values(array_map(static fn (array $plan): string => $plan['id'], $chosen));
        $p['defaultPlan'] = $planOrder[0];
        foreach ($chosen as $plan) {
            if ($plan['available']) {
                $p['defaultPlan'] = $plan['id'];
                break;
            }
        }

        $row = $this->store->mapping($this->serverId, $size['key']);
        $pid = $row !== null ? (int) $row['productId'] : 0;
        $existing = $pid > 0 ? $this->store->product($pid) : null;
        $p['existing'] = $existing === null ? null : ['productId' => $pid, 'name' => $existing['name']];
        $p['mode'] = $existing === null ? self::NEW : (empty($row['complete']) ? self::FINISH : self::UPDATE);

        if ($p['mode'] === self::UPDATE) {
            $this->priceUpdate($p, $row, $size, $chosen, $s, $cycles, $rule, $ctx, $currencies);
        } else {
            // A product being finished keeps every region an earlier run put on it.
            $plans = $chosen;
            if ($p['mode'] === self::FINISH) {
                $this->addExistingPlans($plans, $p, $row, $size);
            }
            $this->priceNew($p, $plans, $s, $cycles, $rule, $ctx);
            if ($p['mode'] === self::FINISH && $existing['hidden'] === false) {
                $this->onSaleNote($p, $pid, $ctx, $currencies);
            }
        }
        return $p;
    }

    /**
     * A product being finished that an earlier run already opened for orders: its other currencies are left as the
     * host set them, and only a currency with no price row yet is written off. The preview says which is which.
     */
    private function onSaleNote(array &$p, int $pid, PriceContext $ctx, array $currencies): void
    {
        $kept = [];
        $off = [];
        foreach ($currencies as $c) {
            if ($c['id'] === $ctx->sellCurrencyId) {
                continue;
            }
            $live = $this->store->productPricing($pid, $c['id']);
            if ($live === []) {
                $off[] = $c['code'];
            } elseif (array_filter($live, static fn (?string $v): bool => $v !== null) !== []) {
                $kept[] = $c['code'];
            }
        }
        $p['keptCurrencies'] = $kept;
        $note = 'Product #' . $pid . ' is already on sale: its ' . $ctx->sellCurrency . ' prices are written as shown.';
        if ($kept !== []) {
            $note .= ' Its prices in ' . implode(', ', $kept) . ' are yours and stay as they are.';
        }
        if ($off !== []) {
            $note .= ' ' . implode(', ', $off) . ' has no price yet and is switched off (not offered).';
        }
        $p['notes'][] = $note;
    }

    /** The images of a server size, or the profile and ports of a proxy. */
    private function orderForm(array &$p, array $chosen, Selection $s, array $size): void
    {
        if ($p['proxy']) {
            $form = $this->reader->planForm((string) reset($chosen)['id']);
            $p['profile'] = $s->profiles[$size['key']] ?? '';
            if ($form['profiles'] === []) {
                $p['problems'][] = $p['name'] . ': Clouduxe lists no protection profile for this plan right now, so it cannot be set up. Reload the catalog later.';
            } elseif (!in_array($p['profile'], $form['profiles'], true)) {
                $p['problems'][] = $p['name'] . ': pick one of its protection profiles.';
            }
            $p['ports'] = $s->ports[$size['key']] ?? '';
            try {
                if (OrderSpec::parsePorts($p['ports']) === []) {
                    $p['problems'][] = $p['name'] . ': type the ports to protect, such as tcp:25565, udp:27015-27030.';
                }
            } catch (ModuleException $e) {
                $p['problems'][] = $p['name'] . ': ' . $e->getMessage();
            }
            return;
        }
        // An image goes on this product only when every chosen region offers it.
        $offered = null;
        $names = [];
        foreach ($chosen as $plan) {
            $form = $this->reader->planForm($plan['id']);
            $names += $form['images'];
            $offered = $offered === null ? array_keys($form['images']) : array_values(array_intersect($offered, array_keys($form['images'])));
        }
        foreach ($s->images as $id) {
            if (in_array($id, $offered ?? [], true)) {
                $p['images'][$id] = Catalog::plainText($names[$id]) ?: $id;
            } elseif (isset($names[$id])) {
                $p['warnings'][] = $names[$id] . ' is left out: not every chosen region of ' . $p['name'] . ' offers it.';
            }
        }
        $p['knownImages'] = array_keys($names);
        if ($p['images'] === []) {
            $p['problems'][] = $p['name'] . ': none of the chosen operating systems is offered in every chosen region. Pick at least one that is.';
        }
    }

    /** Adds to $plans (region => plan) every region the product already carries: its row's plans and its Plan option. */
    private function addExistingPlans(array &$plans, array &$p, array $row, array $size): void
    {
        $byId = [];
        foreach ($size['plans'] as $region => $plan) {
            $byId[$plan['id']] = [(string) $region, $plan];
        }
        foreach ($this->existingPlanIds($row) as $planId => $label) {
            if (in_array($planId, array_map(static fn (array $x): string => $x['id'], $plans), true)) {
                continue;
            }
            if (!isset($byId[$planId])) {
                $p['problems'][] = $p['name'] . ': product #' . $row['productId'] . ' lists ' . $label . ' (' . $planId . '), which is not a plan of this size in your Clouduxe catalog any more. Remove it from the product\'s Plan option, or set its prices by hand.';
                continue;
            }
            [$region, $plan] = $byId[$planId];
            $plans[$region] = $plan;
        }
    }

    /** @return array<string, string> plan id => label of every region the product carries (row and Plan option) */
    private function existingPlanIds(array $row): array
    {
        $out = [];
        foreach ((is_array($row['planIds'] ?? null) ? $row['planIds'] : []) as $region => $planId) {
            $out[(string) $planId] = Catalog::regionLabel(is_string($region) ? $region : '');
        }
        foreach ($this->planSubs((int) $row['productId']) as $value => $sub) {
            $out[$value] ??= $sub['label'];
        }
        return $out;
    }

    /** A new product, or one being finished: every price comes from the quote; cycles it leaves out are off. */
    private function priceNew(array &$p, array $plans, Selection $s, array $cycles, PriceRule $rule, PriceContext $ctx): void
    {
        $labels = [];
        $costs = [];
        foreach ($plans as $region => $plan) {
            $labels[$plan['id']] = Catalog::regionLabel((string) $region);
            $costs[$plan['id']] = $plan['cycles'];
        }
        $quote = Quote::make($p['name'], $costs, $labels, $cycles, $rule, $ctx, $s->typed[$p['sizeKey']] ?? []);
        $p['problems'] = array_merge($p['problems'], $quote->problems);
        $p['notes'] = $quote->notes;
        $p['planIds'] = array_map(static fn (array $plan): string => $plan['id'], $plans);
        $p['labels'] = $labels;
        $p['costs'] = $costs;
        $p['cycles'] = $quote->cycles();
        $p['base'] = array_fill_keys(OrderSpec::CYCLES, null);
        foreach ($quote->base as $months => $minor) {
            $p['base'][$months] = $minor;
        }
        $p['writeBase'] = true;
        $p['subs'] = [];
        foreach ($p['proxy'] ? [] : $p['planIds'] as $planId) {
            $p['subs'][$planId] = array_fill_keys(OrderSpec::CYCLES, 0);
            foreach ($quote->delta[$planId] ?? [] as $months => $minor) {
                $p['subs'][$planId][$months] = $minor;
            }
        }
        $p['lines'] = [];
        foreach ($quote->lines as $l) {
            $p['lines'][] = $l + ['region' => $labels[$l['planId']], 'kept' => false];
        }
    }

    /**
     * A product that exists and is complete. Its price stays in the currency it was made in. Without "Update prices"
     * its live prices stay as they are, and a new region's extra is worked out against them for every cycle the
     * product is sold on. With it, every region the product carries is priced again for the ticked cycles, and every
     * other cycle keeps its live price.
     */
    private function priceUpdate(array &$p, array $row, array $size, array $chosen, Selection $s, array $cycles, PriceRule $rule, PriceContext $ctx, array $currencies): void
    {
        $pid = (int) $row['productId'];
        $p['planIds'] = [];
        $p['labels'] = [];
        $p['costs'] = [];
        $p['cycles'] = [];
        $p['base'] = array_fill_keys(OrderSpec::CYCLES, null);
        $p['writeBase'] = false;
        $p['subs'] = [];
        $p['lines'] = [];
        $p['newPlans'] = [];
        if ((int) $row['currencyId'] !== $ctx->sellCurrencyId) {
            $code = '#' . (int) $row['currencyId'];
            foreach ($currencies as $c) {
                if ($c['id'] === (int) $row['currencyId']) {
                    $code = $c['code'];
                }
            }
            $p['problems'][] = $p['name'] . ': product #' . $pid . ' is priced in ' . $code . '. Pick ' . $code . ' as the WHMCS currency to change it here; set its other currencies on the product\'s Pricing tab.';
            return;
        }

        $live = self::minor($this->store->productPricing($pid, $ctx->sellCurrencyId), $ctx->sellCurrency);
        $subs = $p['proxy'] ? [] : $this->planSubs($pid);
        $liveExtra = [];
        foreach ($subs as $value => $sub) {
            $liveExtra[$value] = self::minor($this->store->subOptionPricing($sub['id'], $ctx->sellCurrencyId), $ctx->sellCurrency);
        }
        $byId = [];
        foreach ($size['plans'] as $region => $plan) {
            $byId[$plan['id']] = [(string) $region, $plan];
        }
        $existing = $this->existingPlanIds($row);
        $new = [];
        foreach ($chosen as $region => $plan) {
            if (!isset($existing[$plan['id']])) {
                $new[$plan['id']] = [(string) $region, $plan];
            }
        }
        if ($p['proxy']) {
            $new = [];
        }

        // Every plan the product will carry, with its label and cost.
        $all = [];
        foreach ($existing as $planId => $label) {
            $all[$planId] = isset($byId[$planId]) ? $byId[$planId] : null;
            $p['labels'][$planId] = isset($byId[$planId]) ? Catalog::regionLabel($byId[$planId][0]) : $label;
        }
        foreach ($new as $planId => $item) {
            $all[$planId] = $item;
            $p['labels'][$planId] = Catalog::regionLabel($item[0]);
        }
        foreach ($all as $planId => $item) {
            if ($item !== null) {
                $p['planIds'][$item[0]] = $planId;
                $p['costs'][$planId] = $item[1]['cycles'];
            }
        }
        $p['newPlans'] = array_keys($new);

        $quote = null;
        $base = $live;
        if ($s->updatePrices) {
            foreach ($all as $planId => $item) {
                if ($item === null) {
                    $p['problems'][] = $p['name'] . ': product #' . $pid . ' lists ' . $p['labels'][$planId] . ' (' . $planId . '), which is not a plan of this size in your Clouduxe catalog any more, so its prices cannot be updated. Remove it from the product\'s Plan option first.';
                }
            }
            if ($p['problems'] !== []) {
                return;
            }
            $quote = Quote::make($p['name'], $p['costs'], $p['labels'], $cycles, $rule, $ctx, $s->typed[$p['sizeKey']] ?? []);
            $p['problems'] = array_merge($p['problems'], $quote->problems);
            $p['notes'] = $quote->notes;
            foreach ($quote->base as $months => $minor) {
                $base[$months] = $minor;
            }
            $p['cycles'] = $quote->cycles();
            $p['writeBase'] = true;
        }
        $p['base'] = $base;

        $typed = $s->typed[$p['sizeKey']] ?? [];
        $unchecked = false;
        foreach ($all as $planId => $item) {
            $isNew = isset($new[$planId]);
            $repriced = $quote !== null;
            if (!$isNew && !$repriced) {
                // Only shown: what customers pay today in this region.
                $this->keptLines($p, $planId, $item, $base, $liveExtra[$planId] ?? [], $ctx);
                continue;
            }
            $extra = $isNew ? array_fill_keys(OrderSpec::CYCLES, 0) : array_replace(array_fill_keys(OrderSpec::CYCLES, 0), array_map(static fn (?int $v): int => $v ?? 0, $liveExtra[$planId] ?? []));
            $refused = false;
            foreach (OrderSpec::CYCLES as $months) {
                if ($base[$months] === null) {
                    continue;
                }
                if ($quote !== null && isset($quote->base[$months])) {
                    $extra[$months] = $quote->delta[$planId][$months] ?? 0;
                    continue;
                }
                if (!$isNew) {
                    // An existing region on a cycle not ticked: its live extra stays, so its price stays.
                    $this->keptLines($p, $planId, $item, [$months => $base[$months]] + array_fill_keys(OrderSpec::CYCLES, null), $liveExtra[$planId] ?? [], $ctx);
                    continue;
                }
                // A new region on a cycle the product is sold on: its own price, against the live price.
                $cost = $item[1]['cycles'][$months] ?? null;
                if (!Quote::sellable($cost)) {
                    $p['problems'][] = $p['name'] . ', ' . $p['labels'][$planId] . ': Clouduxe has no price for ' . strtolower(Quote::cycleName($months)) . ', which product #' . $pid . ' is sold on, so this region cannot be added. Untick it, or switch that cycle off on the product first.';
                    $refused = true;
                    break;
                }
                if ($rule->computed()) {
                    $target = $rule->apply((int) $cost, $months, $ctx->costCurrency);
                } else {
                    $target = Money::parse((string) ($typed[$months] ?? ''), $ctx->sellCurrency) ?? $base[$months];
                }
                $extra[$months] = max(0, $target - $base[$months]);
                $sell = $base[$months] + $extra[$months];
                $inSell = $ctx->costInSellCurrency((int) $cost);
                $below = $inSell !== null && $sell < $inSell;
                $unchecked = $unchecked || $inSell === null;
                $p['lines'][] = ['planId' => $planId, 'region' => $p['labels'][$planId], 'months' => $months, 'cost' => (int) $cost, 'costInSell' => $inSell, 'sell' => $sell,
                    'marginBp' => $inSell === null ? null : Money::marginBasisPoints($sell, $inSell), 'below' => $below, 'kept' => false];
                if ($below && !$rule->allowBelowCost) {
                    $p['problems'][] = $p['name'] . ', ' . $p['labels'][$planId] . ', ' . strtolower(Quote::cycleName($months)) . ': customers would pay ' . Money::show($sell, $ctx->sellCurrency)
                        . ', below your cost of ' . Money::show($inSell, $ctx->sellCurrency) . ' (excluding tax). Raise the price, or tick "Allow prices below cost".';
                }
            }
            if ($quote !== null) {
                foreach ($quote->lines as $l) {
                    if ($l['planId'] === $planId) {
                        $p['lines'][] = $l + ['region' => $p['labels'][$planId], 'kept' => false];
                    }
                }
            }
            if (!$refused) {
                $p['subs'][$planId] = $extra;
            }
        }
        if ($unchecked && !$rule->allowUnchecked) {
            $p['problems'][] = $p['name'] . ': WHMCS has no exchange rate for ' . $ctx->costCurrency . ', so these ' . $ctx->sellCurrency . ' prices cannot be compared with your cost. Check them yourself, then tick "I checked these prices cover my cost".';
        }
        if ($new !== []) {
            // A new region's extra can only be priced in this currency: refuse it while the product sells in another.
            foreach ($currencies as $c) {
                if ($c['id'] === $ctx->sellCurrencyId) {
                    continue;
                }
                $on = array_filter($this->store->productPricing($pid, $c['id']), static fn (?string $v): bool => $v !== null);
                if ($on !== []) {
                    $p['problems'][] = $p['name'] . ': product #' . $pid . ' is also sold in ' . $c['code'] . ', and a new region\'s extra is never converted for you. Add the region on the product\'s Plan option by hand, or switch ' . $c['code'] . ' off for this product first.';
                }
            }
        }
        usort($p['lines'], static fn (array $a, array $b): int => [$a['planId'], $a['months']] <=> [$b['planId'], $b['months']]);
    }

    /**
     * Preview lines for a region whose price does not change: what its customers pay today. A cycle the product sells
     * on that Clouduxe has no price for is shown (cost unknown) with a warning, never left out.
     */
    private function keptLines(array &$p, string $planId, ?array $item, array $base, array $extra, PriceContext $ctx): void
    {
        $unpriced = [];
        foreach ($base as $months => $minor) {
            if ($minor === null) {
                continue;
            }
            $cost = $item[1]['cycles'][$months] ?? null;
            $sell = $minor + ($extra[$months] ?? 0);
            if (!Quote::sellable($cost)) {
                $unpriced[] = strtolower(Quote::cycleName((int) $months));
                $p['lines'][] = ['planId' => $planId, 'region' => $p['labels'][$planId], 'months' => (int) $months, 'cost' => null, 'costInSell' => null, 'sell' => $sell,
                    'marginBp' => null, 'below' => false, 'kept' => true, 'unpriced' => true];
                continue;
            }
            $inSell = $ctx->costInSellCurrency((int) $cost);
            $p['lines'][] = ['planId' => $planId, 'region' => $p['labels'][$planId], 'months' => (int) $months, 'cost' => (int) $cost, 'costInSell' => $inSell, 'sell' => $sell,
                'marginBp' => $inSell === null ? null : Money::marginBasisPoints($sell, $inSell), 'below' => $inSell !== null && $sell < $inSell, 'kept' => true];
        }
        if ($unpriced !== []) {
            $warning = $item === null
                ? $p['labels'][$planId] . ' (' . $planId . ') is not a plan of this size in your Clouduxe catalog, so there is no Clouduxe price for the cycles you sell it on (' . implode(', ', $unpriced) . '). Its price stays as it is; remove it from the product\'s Plan option if you do not sell it.'
                : $p['labels'][$planId] . ': no Clouduxe price for ' . implode(', ', $unpriced) . ', which you sell, so its margin cannot be checked. Its price stays as it is. Switch that cycle off on the product, or check the plan in the Clouduxe panel.';
            if (!in_array($warning, $p['warnings'], true)) {
                $p['warnings'][] = $warning;
            }
        }
    }

    /** @return array{id: int, name: string} id 0 for a new group, made on Create */
    private function group(Selection $s): array
    {
        if ($s->groupId > 0) {
            foreach ($this->store->productGroups() as $g) {
                if ($g['id'] === $s->groupId) {
                    return $g;
                }
            }
            throw new PricingError('That product group no longer exists in WHMCS. Pick another, or type a name for a new one.');
        }
        $name = Catalog::plainText($s->groupName);
        if ($name === '') {
            throw new PricingError('Pick a product group, or type a name for a new one.');
        }
        return $this->findProductGroup($name) ?? ['id' => 0, 'name' => $name];
    }

    /** The WHMCS product group with this name, compared as groupKey() does, or null. */
    private function findProductGroup(string $name): ?array
    {
        $key = self::groupKey($name);
        foreach ($this->store->productGroups() as $g) {
            if (self::groupKey($g['name']) === $key) {
                return $g;
            }
        }
        return null;
    }

    /**
     * A product group name as it is compared: HTML entities decoded (WHMCS may store or post "&amp;" for "&"), spaces
     * collapsed, case ignored. The same key finds an existing group, and names the claim that makes a new one.
     */
    public static function groupKey(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', Selection::text($name))));
    }

    /** @return array{id: int, name: string} id 0 to make a group named Clouduxe holding the server, on Create */
    private function serverGroup(Selection $s): array
    {
        $groups = $this->store->serverGroups($this->serverId);
        if ($s->serverGroupId > 0) {
            foreach ($groups as $g) {
                if ($g['id'] === $s->serverGroupId) {
                    return $g;
                }
            }
            throw new PricingError('That server group does not hold the Clouduxe server. Pick another.');
        }
        return $groups[0] ?? ['id' => 0, 'name' => 'Clouduxe'];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Create

    /** The claim row's key while a new product group with this name is made (rows of server 0 hold group claims). */
    public static function groupClaimKey(string $name): string
    {
        return 'group:' . substr(hash('sha256', self::groupKey($name)), 0, 40);
    }

    /** The claim row's key while the server group of a Clouduxe server is made. */
    public static function serverGroupClaimKey(int $serverId): string
    {
        return 'servergroup:' . $serverId;
    }

    /**
     * Finds or makes the product group and the server group a prepared selection needs, writing their ids into
     * $resolved. Answers null when both are ready, or why nothing new can be created now.
     *
     * @param array{group: int, serverGroup: int} $resolved
     */
    private function resolveGroups(array $prepared, int $now, array &$resolved): ?string
    {
        if ($resolved['group'] === 0) {
            $name = $prepared['group']['name'];
            $id = $this->resolveGroup(self::groupClaimKey($name), $now, fn (): ?int => $this->findProductGroup($name)['id'] ?? null, fn (): int => $this->store->createProductGroup($name), 'the product group "' . $name . '"');
            if (is_string($id)) {
                return $id;
            }
            $resolved['group'] = $id;
        }
        if ($resolved['serverGroup'] === 0) {
            $id = $this->resolveGroup(self::serverGroupClaimKey($this->serverId), $now, fn (): ?int => $this->store->serverGroups($this->serverId)[0]['id'] ?? null, fn (): int => $this->store->createServerGroup($this->serverId, $prepared['serverGroup']['name']), 'the server group for this Clouduxe server');
            if (is_string($id)) {
                return $id;
            }
            $resolved['serverGroup'] = $id;
        }
        return null;
    }

    /**
     * One group: the one WHMCS has now, or made under a claim row in mod_clouduxe_catalog (server 0, $key, unique like
     * every row there), so two requests never both make it. A request that finds the claim held refuses; one that
     * wins the claim looks again before it makes the group, then frees the claim. A claim older than CLAIM_SECONDS is
     * a request that stopped: whatever it made is found by $find, and the claim is taken over.
     *
     * @param \Closure(): ?int $find
     * @param \Closure(): int  $make
     * @return int|string the group id, or why it cannot be had now
     */
    private function resolveGroup(string $key, int $now, \Closure $find, \Closure $make, string $what): int|string
    {
        $busy = 'another Create is making ' . $what . ' right now. Reload this page in a minute and run Create again; nothing is made twice.';
        $id = $find();
        if ($id !== null && $id > 0) {
            return $id;
        }
        $row = $this->store->mapping(0, $key);
        if ($row !== null) {
            $seen = (int) $row['claimedAt'];
            if ($now - $seen < self::CLAIM_SECONDS || !$this->store->releaseClaim(0, $key, $seen)) {
                return $busy;
            }
        }
        if (!$this->store->claim(0, $key, 'group', $now)) {
            return $busy;
        }
        try {
            $id = $find();
            if ($id === null || $id <= 0) {
                $id = $make();
            }
        } catch (\Throwable $e) {
            return $what . ' could not be made: ' . self::why($e) . '. Nothing was created; fix this and run Create again.';
        } finally {
            $this->store->releaseClaim(0, $key, $now);
        }
        return $id;
    }

    /** @param array{group: int, serverGroup: int} $resolved */
    private function create(array $p, array $prepared, int $now, array $resolved): array
    {
        $key = $p['sizeKey'];
        $busy = ['level' => 'warning', 'text' => $p['name'] . ' is being set up by another request right now. Reload this page in a few minutes.'];
        $row = $this->store->mapping($this->serverId, $key);
        $note = '';
        if ($row !== null) {
            $pid = (int) $row['productId'];
            if ($pid === 0) {
                $seen = (int) $row['claimedAt'];
                if ($now - $seen < self::CLAIM_SECONDS) {
                    return $busy;
                }
                // A claim left by a request that stopped: it may have made the product without recording it. Only a
                // product carrying this very claim's marker is taken over, never one the host paused by hand.
                $groups = array_map(static fn (array $g): int => $g['id'], $this->store->serverGroups($this->serverId));
                $orphan = $this->store->orphanProduct(self::marker($row), $p['sizePlanIds'], $groups);
                if ($orphan !== null) {
                    if (!$this->store->lock($this->serverId, $key, $seen, $now)) {
                        return $busy;
                    }
                    $this->store->saveMapping($this->serverId, $key, $this->record($p, $prepared, $orphan, $now));
                    return $this->finish($orphan, $p, $prepared, $now, 'Finished setting up ' . $p['name'] . ' (product #' . $orphan . '), which an earlier Create left half done.');
                }
                if (!$this->store->releaseClaim($this->serverId, $key, $seen)) {
                    return $busy;
                }
            } else {
                if ($this->store->product($pid) !== null) {
                    // Another request made and recorded this size after this one's preview.
                    return ['level' => 'warning', 'text' => $p['name'] . ' was made as product #' . $pid . ' by another request since the preview, so nothing was done to it. Preview again.'];
                }
                // The recorded product was deleted in WHMCS (prepare found no product).
                if (!$this->store->releaseMapping($this->serverId, $key, $pid)) {
                    return $busy;
                }
                $note = ' Its earlier product #' . $pid . ' was deleted in WHMCS, so a new one was made.';
            }
        }
        if (!$this->store->claim($this->serverId, $key, $p['type'], $now)) {
            return $busy;
        }
        $claimed = $this->store->mapping($this->serverId, $key);
        if ($claimed === null || (int) $claimed['productId'] !== 0 || (int) $claimed['claimedAt'] !== $now) {
            return $busy;
        }
        $pid = 0;
        $recorded = false;
        try {
            $this->store->addProduct([
                'name' => $p['name'],
                'description' => $p['description'],
                'groupId' => $resolved['group'],
                'type' => $p['proxy'] ? 'other' : 'server',
                'serverGroupId' => $resolved['serverGroup'],
                'settings' => [
                    1 => $p['defaultPlan'],
                    2 => $p['proxy'] ? '' : (string) array_key_first($p['images']),
                    3 => self::CYCLE_MATCH,
                    5 => $p['proxy'] ? $p['profile'] : '',
                    6 => $p['proxy'] ? $p['ports'] : '',
                    self::MARKER_SETTING => self::marker($claimed),
                ],
            ], function (int $id) use (&$pid, &$recorded, $p, $prepared, $key, $now): void {
                // Recorded before anything else is written, so a run that stops here never leads to a second product.
                $pid = $id;
                $this->store->saveMapping($this->serverId, $key, $this->record($p, $prepared, $id, $now));
                $recorded = true;
            });
        } catch (\Throwable $e) {
            if ($pid === 0) {
                $this->store->releaseClaim($this->serverId, $key, $now);
                return ['level' => 'danger', 'text' => $p['name'] . ' was not created: ' . self::why($e) . '. Nothing was made for it; fix this and run Create again.'];
            }
            // Made but not recorded, or recorded but not set up: free the claim so the next run takes it over.
            $this->store->unlock($this->serverId, $key, $now);
            return self::halfDone($pid, $p, $e);
        }
        if (!$recorded) {
            $this->store->unlock($this->serverId, $key, $now);
            return self::halfDone($pid, $p, new PricingError('the product was not recorded'));
        }
        $regions = $p['proxy'] ? '' : ' Regions: ' . implode(', ', $p['labels']) . '.';
        return $this->finish($pid, $p, $prepared, $now, 'Created ' . $p['name'] . ' as product #' . $pid . ' in ' . $prepared['group']['name'] . '.' . $regions . ' Sold on ' . self::cycleList($p['cycles']) . '.' . $note);
    }

    /**
     * Everything after the product itself, in an order that never lets a customer order it half made: its options, a
     * proxy's origin fields, then its prices in every WHMCS currency, then it is opened for orders, and last it is
     * marked complete. The row taken at $now is freed at the end, whatever happened.
     */
    private function finish(int $pid, array $p, array $prepared, int $now, string $success): array
    {
        $opened = false;
        try {
            // A product an earlier run opened, then stopped before marking it complete, is already on sale.
            $opened = ($this->store->product($pid)['hidden'] ?? true) === false;
            $ctx = $prepared['context'];
            // Options, fields and prices in one transaction: a product already on sale never shows a mix of prices.
            $onSale = $opened;
            $this->store->transaction(function () use ($pid, $p, $ctx, $onSale): void {
                $this->options($pid, $p, $ctx, true);
                if ($p['proxy']) {
                    $this->store->ensureCustomField($pid, 'Origin IP', 'The IPv4 address of your server with us that this proxy protects.');
                    $this->store->ensureCustomField($pid, 'Origin Port', 'The port on that server the proxy sends traffic to.');
                }
                foreach ($this->store->currencies() as $c) {
                    if ($c['id'] === $ctx->sellCurrencyId) {
                        $this->store->setProductPricing($pid, $c['id'], $this->stored($p['base'], $ctx));
                    } elseif (!$onSale || $this->store->productPricing($pid, $c['id']) === []) {
                        // Off (-1.00) while the product is not on sale; once it is, only where it has no price row
                        // yet, so a currency the host priced is never switched off under its customers.
                        $this->store->setProductPricing($pid, $c['id'], self::off());
                    }
                }
            });
            $this->store->openProduct($pid);
            $opened = true;
            $this->store->saveMapping($this->serverId, $p['sizeKey'], $this->record($p, $prepared, $pid, $now) + ['complete' => true]);
        } catch (\Throwable $e) {
            return self::halfDone($pid, $p, $e, $opened, $opened && !$this->atomic());
        } finally {
            $this->store->unlock($this->serverId, $p['sizeKey'], $now);
        }
        return ['level' => 'success', 'text' => $success];
    }

    /**
     * Runs $work on a product that exists, holding its row so a second request (a double click) cannot write it at
     * the same time. Refuses when the row changed since the preview.
     *
     * @param \Closure(): array $work
     */
    private function locked(array $p, int $now, \Closure $work): array
    {
        $row = $this->store->mapping($this->serverId, $p['sizeKey']);
        if ($row === null || (int) $row['productId'] !== (int) $p['existing']['productId'] || ($p['mode'] === self::UPDATE) !== !empty($row['complete'])) {
            return ['level' => 'warning', 'text' => $p['name'] . ' changed since the preview, so nothing was done to it. Preview again.'];
        }
        $seen = (int) $row['claimedAt'];
        if (($seen !== 0 && $now - $seen < self::CLAIM_SECONDS) || !$this->store->lock($this->serverId, $p['sizeKey'], $seen, $now)) {
            return ['level' => 'warning', 'text' => $p['name'] . ' (product #' . $p['existing']['productId'] . ') is being changed by another request right now. Reload this page in a few minutes.'];
        }
        return $work();
    }

    /**
     * @param bool $opened  whether the product was already opened for orders when it stopped
     * @param bool $partial whether its price writes may have landed in part (the tables cannot undo a write)
     */
    private static function halfDone(int $pid, array $p, \Throwable $e, bool $opened = false, bool $partial = false): array
    {
        if ($opened) {
            return ['level' => 'danger', 'text' => 'Product #' . $pid . ' (' . $p['name'] . ') is open for orders, but finishing its setup stopped: ' . self::why($e) . '. '
                . ($partial ? self::PARTIAL . '. ' : '') . 'Run Create again to finish it: it will not make a second product.'];
        }
        return ['level' => 'danger', 'text' => 'Product #' . $pid . ' (' . $p['name'] . ') was made, but setting it up stopped: ' . self::why($e) . '. It cannot be ordered: it stays hidden and not for sale. Run Create again to finish it: it will not make a second product.'];
    }

    private static function why(\Throwable $e): string
    {
        return $e instanceof PricingError || $e instanceof ModuleException ? rtrim($e->getMessage(), '.') : 'WHMCS refused a change (' . get_class($e) . ')';
    }

    private function update(array $p, array $prepared, Selection $s, int $now): array
    {
        $pid = (int) $p['existing']['productId'];
        $ctx = $prepared['context'];
        try {
            // One transaction: new regions with their prices, every region's extra and the product's own price land
            // together, so customers never see a mix of old and new prices, or a new region without its price.
            $added = $this->store->transaction(function () use ($pid, $p, $prepared, $s, $ctx, $now): array {
                $added = $this->options($pid, $p, $ctx, false);
                if ($p['writeBase']) {
                    // The product's own price last, after every region's extra.
                    $this->store->setProductPricing($pid, $ctx->sellCurrencyId, $this->stored($p['base'], $ctx));
                }
                $row = $this->store->mapping($this->serverId, $p['sizeKey']) ?? [];
                $planIds = (is_array($row['planIds'] ?? null) ? $row['planIds'] : []) + $p['planIds'];
                $cost = is_array($row['cost'] ?? null) ? $row['cost'] : [];
                foreach ($p['costs'] as $planId => $byMonths) {
                    if ($s->updatePrices || in_array($planId, $p['newPlans'], true)) {
                        $cost[$planId] = $byMonths;
                    }
                }
                $fields = ['planIds' => $planIds, 'cost' => $cost, 'updatedAt' => $now];
                if ($s->updatePrices) {
                    // Every region was priced again from today's costs, in today's Clouduxe currency.
                    $fields['rule'] = $prepared['rule']->toArray();
                    $fields['currency'] = $ctx->costCurrency;
                }
                $this->store->saveMapping($this->serverId, $p['sizeKey'], $fields);
                return $added;
            });
        } catch (\Throwable $e) {
            return ['level' => 'danger', 'text' => $p['name'] . ' (product #' . $pid . ') was not updated: ' . self::why($e) . '. '
                . ($this->atomic() ? 'Nothing was changed on it; run Create again.' : self::PARTIAL . ', then run Create again.')];
        } finally {
            $this->store->unlock($this->serverId, $p['sizeKey'], $now);
        }
        $what = $added === [] ? 'nothing new to add' : 'added ' . implode(', ', $added);
        $prices = $s->updatePrices ? 'prices updated for ' . self::cycleList($p['cycles']) . ' (other cycles keep their prices)' : 'prices left as they are (tick "Update prices on products that already exist" to change them)';
        return ['level' => $added === [] && !$s->updatePrices ? 'info' : 'success', 'text' => $p['name'] . ' is already product #' . $pid . ': ' . $what . '; ' . $prices . '.'];
    }

    /**
     * Makes sure the product's configurable options hold its regions and images, and writes each region's extra as
     * the preview worked it out (in the product's currency; other currencies get 0.00 on a new entry, as the product
     * is off there). Answers what was added, for the message.
     *
     * @return list<string>
     */
    private function options(int $pid, array $p, PriceContext $ctx, bool $new): array
    {
        $added = [];
        if ($p['proxy']) {
            return $added;
        }
        $currencies = $this->store->currencies();
        $gid = $this->store->configGroup($pid) ?? $this->store->createConfigGroup($pid, $p['name'] . ' (Clouduxe)');
        $planOption = $this->store->option($gid, self::PLAN_OPTION) ?? $this->store->createOption($gid, self::PLAN_OPTION, 1);
        $subs = [];
        foreach ($this->store->subOptions($planOption) as $sub) {
            $subs[$sub['value']] = $sub;
        }
        $order = count($subs);
        foreach ($p['subs'] as $planId => $extra) {
            $prices = $this->stored($extra, $ctx, '0.00');
            if (!isset($subs[$planId])) {
                $subId = $this->store->createSubOption($planOption, $planId, $p['labels'][$planId], ++$order);
                foreach ($currencies as $c) {
                    $this->store->setSubOptionPricing($subId, $c['id'], $c['id'] === $ctx->sellCurrencyId ? $prices : self::zero());
                }
                if (!$new) {
                    $added[] = $p['labels'][$planId];
                }
            } else {
                $this->store->setSubOptionPricing($subs[$planId]['id'], $ctx->sellCurrencyId, $prices);
            }
        }
        if ($p['images'] !== []) {
            $osOption = $this->store->option($gid, self::OS_OPTION) ?? $this->store->createOption($gid, self::OS_OPTION, 2);
            $have = [];
            foreach ($this->store->subOptions($osOption) as $sub) {
                $have[$sub['value']] = true;
            }
            $order = count($have);
            foreach ($p['images'] as $id => $name) {
                if (isset($have[$id])) {
                    continue;
                }
                $subId = $this->store->createSubOption($osOption, $id, $name, ++$order);
                foreach ($currencies as $c) {
                    $this->store->setSubOptionPricing($subId, $c['id'], self::zero());
                }
                if (!$new) {
                    $added[] = $name;
                }
            }
        }
        return $added;
    }

    /** @return array<string, array{id: int, label: string, hidden: bool}> plan id => its entry in the product's "Plan" option */
    private function planSubs(int $productId): array
    {
        $gid = $this->store->configGroup($productId);
        $option = $gid === null ? null : $this->store->option($gid, self::PLAN_OPTION);
        $out = [];
        foreach ($option === null ? [] : $this->store->subOptions($option) as $sub) {
            $out[$sub['value']] = ['id' => $sub['id'], 'label' => $sub['label'], 'hidden' => $sub['hidden']];
        }
        return $out;
    }

    /** @param array<int, ?string> $stored @return array<int, ?int> every cycle, in minor units, null for off */
    private static function minor(array $stored, string $currency): array
    {
        $out = array_fill_keys(OrderSpec::CYCLES, null);
        foreach ($stored as $months => $price) {
            if (array_key_exists($months, $out)) {
                $out[$months] = $price === null ? null : Money::fromStored($price, $currency);
            }
        }
        return $out;
    }

    /** @param array<int, ?int> $minor @return array<int, ?string> every cycle as WHMCS stores it ($off for a cycle with no price) */
    private function stored(array $minor, PriceContext $ctx, ?string $off = null): array
    {
        $out = array_fill_keys(OrderSpec::CYCLES, $off);
        foreach ($minor as $months => $v) {
            if ($v !== null && array_key_exists($months, $out)) {
                $out[$months] = Money::toStored($v, $ctx->sellCurrency);
            }
        }
        return $out;
    }

    /** @return array<int, null> */
    private static function off(): array
    {
        return array_fill_keys(OrderSpec::CYCLES, null);
    }

    /** @return array<int, string> */
    private static function zero(): array
    {
        return array_fill_keys(OrderSpec::CYCLES, '0.00');
    }

    /**
     * The marker a claim row writes on the product it makes: the row's id and the time it was claimed (its updatedAt,
     * which nothing changes until the product is recorded; unlock() resets claimedAt, so that cannot be used).
     */
    public static function marker(array $row): string
    {
        return 'cxcatalog:' . (int) ($row['id'] ?? 0) . ':' . (int) ($row['updatedAt'] ?? 0);
    }

    private function record(array $p, array $prepared, int $pid, int $now): array
    {
        return [
            'productId' => $pid,
            'type' => $p['type'],
            'planIds' => $p['planIds'],
            'currency' => $prepared['context']->costCurrency,
            'currencyId' => $prepared['context']->sellCurrencyId,
            'cost' => $p['costs'],
            'rule' => $prepared['rule']->toArray(),
            'updatedAt' => $now,
        ];
    }

    /** @param list<int> $cycles */
    public static function cycleList(array $cycles): string
    {
        return implode(', ', array_map(static fn (int $m): string => Quote::cycleName($m), $cycles));
    }
}
