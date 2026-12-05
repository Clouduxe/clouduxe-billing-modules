<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;

/**
 * Turns a host's choices into WHMCS products, the same way the README's manual steps make them by hand:
 *  - one product per size, of type Server (Other for a proxy), with module Clouduxe, the server group, the size's
 *    default plan, the first chosen OS, and the billing cycle "match the service";
 *  - a configurable option group with an option "Plan" (one "plan id|Region" entry per chosen region) and an option
 *    "Operating System" (one "image id|Name" entry per chosen image);
 *  - the prices from the Quote, in the chosen WHMCS currency; every other WHMCS currency gets the product's cycles off
 *    (-1.00, WHMCS's "not offered"), never 0.00, so nothing is ever free by accident.
 *
 * Every product is recorded in mod_clouduxe_catalog under its size, with its plan ids and the cost when it was made.
 * Running Create again for a size never makes a second product: it adds what is missing (new regions, new images) and
 * changes the prices only when the host asks for that.
 */
final class Builder
{
    /** WHMCS's own words for the billing cycle setting the module reads ("match the service's cycle"). */
    public const CYCLE_MATCH = 'match';

    /** How long a claim with no product yet is taken to be another request still at work, in seconds. */
    public const CLAIM_SECONDS = 600;

    public const PLAN_OPTION = 'Plan';
    public const OS_OPTION = 'Operating System';

    public function __construct(private readonly Store $store, private readonly CatalogReader $reader, private readonly int $serverId)
    {
    }

    /**
     * Checks the selection against the catalog and WHMCS, and prices every product. Throws PricingError for a choice
     * that makes the whole request unusable; a product's own problems are in its quote.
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
        $ctx = PriceContext::from($currency, $s->currencyId, $this->store->currencies());
        $rule = PriceRule::fromInput($s->rule, $currency);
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
            $products[] = $this->product($size, $planIds, $s, $cycles, $rule, $ctx);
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

    /** Whether every product can be created as previewed. */
    public static function ready(array $prepared): bool
    {
        foreach ($prepared['products'] as $p) {
            if (!$p['quote']->ok() || $p['problems'] !== []) {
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
        foreach ($prepared['products'] as $p) {
            try {
                $messages[] = $this->applyOne($p, $prepared, $s, $now, $resolved);
            } catch (PricingError $e) {
                $messages[] = ['level' => 'danger', 'text' => $p['name'] . ': ' . $e->getMessage()];
            }
        }
        return $messages;
    }

    /** A hash of the costs a preview was made from: Create refuses when the live costs no longer match it. */
    public static function fingerprint(array $products, PriceContext $ctx): string
    {
        $facts = [$ctx->costCurrency, $ctx->sellCurrency, $ctx->costRate, $ctx->sellRate];
        foreach ($products as $p) {
            $facts[] = [$p['sizeKey'], $p['costs'], $p['quote']->base, $p['quote']->delta];
        }
        return hash('sha256', (string) json_encode($facts));
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function product(array $size, array $planIds, Selection $s, array $cycles, PriceRule $rule, PriceContext $ctx): array
    {
        $chosen = [];
        foreach ($size['plans'] as $region => $plan) {
            if (in_array($plan['id'], $planIds, true)) {
                $chosen[(string) $region] = $plan;
            }
        }
        if (count($chosen) !== count($planIds)) {
            throw new PricingError('A plan you picked for ' . $size['name'] . ' is no longer in your Clouduxe catalog. Reload the catalog and pick again.');
        }
        $labels = [];
        $costs = [];
        $problems = [];
        $warnings = [];
        foreach ($chosen as $region => $plan) {
            $labels[$plan['id']] = Catalog::regionLabel($region);
            $costs[$plan['id']] = $plan['cycles'];
            if (!$plan['available']) {
                $warnings[] = Catalog::regionLabel($region) . ' is sold out right now: an order for it fails until it is back. Untick it, or hide it later from Sync.';
            }
        }
        $isProxy = $size['type'] === 'proxy' || array_keys($chosen) === [''];
        $images = [];
        $known = [];
        $profile = '';
        $ports = '';
        if ($isProxy) {
            $form = $this->reader->planForm((string) reset($chosen)['id']);
            $profile = $s->profiles[$size['key']] ?? '';
            if ($form['profiles'] !== [] && !in_array($profile, $form['profiles'], true)) {
                $problems[] = $size['name'] . ': pick one of its protection profiles.';
            }
            $ports = $s->ports[$size['key']] ?? '';
            try {
                if (OrderSpec::parsePorts($ports) === []) {
                    $problems[] = $size['name'] . ': type the ports to protect, such as tcp:25565, udp:27015-27030.';
                }
            } catch (ModuleException $e) {
                $problems[] = $size['name'] . ': ' . $e->getMessage();
            }
        } else {
            // An image goes on this product only when every chosen region offers it.
            $offered = null;
            $names = [];
            foreach ($chosen as $plan) {
                $form = $this->reader->planForm($plan['id']);
                $names += $form['images'];
                $known += $form['images'];
                $offered = $offered === null ? array_keys($form['images']) : array_values(array_intersect($offered, array_keys($form['images'])));
            }
            foreach ($s->images as $id) {
                if (in_array($id, $offered ?? [], true)) {
                    $images[$id] = $names[$id];
                } elseif (isset($names[$id])) {
                    $warnings[] = $names[$id] . ' is left out: not every chosen region of ' . $size['name'] . ' offers it.';
                }
            }
            if ($images === []) {
                $problems[] = $size['name'] . ': none of the chosen operating systems is offered in every chosen region. Pick at least one that is.';
            }
        }
        $quote = Quote::make($size['name'], $costs, $labels, $cycles, $rule, $ctx, $s->typed[$size['key']] ?? []);
        $existing = $this->store->mapping($size['key']);
        $existingProduct = $existing !== null && (int) $existing['productId'] > 0 ? $this->store->product((int) $existing['productId']) : null;
        $planOrder = array_values(array_map(static fn (array $p): string => $p['id'], $chosen));
        $default = $planOrder[0];
        foreach ($chosen as $plan) {
            if ($plan['available']) {
                $default = $plan['id'];
                break;
            }
        }
        return [
            'sizeKey' => $size['key'],
            'type' => $size['type'],
            'name' => $size['name'],
            'description' => $size['description'],
            'proxy' => $isProxy,
            'planIds' => array_map(static fn (array $p): string => $p['id'], $chosen),
            'labels' => $labels,
            'defaultPlan' => $default,
            'costs' => $costs,
            'images' => $images,
            'profile' => $profile,
            'ports' => $ports,
            'quote' => $quote,
            'problems' => $problems,
            'warnings' => $warnings,
            'existing' => $existingProduct === null ? null : ['productId' => (int) $existing['productId'], 'name' => $existingProduct['name']],
            'knownImages' => array_keys($known),
        ];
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
        $name = trim($s->groupName);
        if ($name === '') {
            throw new PricingError('Pick a product group, or type a name for a new one.');
        }
        foreach ($this->store->productGroups() as $g) {
            if (strcasecmp($g['name'], $name) === 0) {
                return $g;
            }
        }
        return ['id' => 0, 'name' => $name];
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

    /** @param array{group: int, serverGroup: int} $resolved */
    private function applyOne(array $p, array $prepared, Selection $s, int $now, array &$resolved): array
    {
        $key = $p['sizeKey'];
        $row = $this->store->mapping($key);
        $note = '';
        if ($row !== null) {
            $pid = (int) $row['productId'];
            if ($pid === 0) {
                if ($now - (int) ($row['claimedAt'] ?? 0) < self::CLAIM_SECONDS) {
                    return ['level' => 'warning', 'text' => $p['name'] . ' is being created by another request right now. Reload this page in a few minutes.'];
                }
                $this->store->releaseMapping($key);
            } elseif ($this->store->product($pid) === null) {
                $this->store->releaseMapping($key);
                $note = ' Its earlier product #' . $pid . ' was deleted in WHMCS, so a new one was made.';
            } elseif (empty($row['complete'])) {
                // An earlier Create stopped after making the product: finish it in full, whatever the boxes say.
                return $this->finishOrReport($pid, $p, $prepared, $now, 'Finished setting up ' . $p['name'] . ' (product #' . $pid . '), which an earlier Create left half done.');
            } else {
                return $this->update($p, $prepared, $s, $row, $now);
            }
        }
        if (!$this->store->claim($key, $this->serverId, $p['type'], $now)) {
            return ['level' => 'warning', 'text' => $p['name'] . ' is being created by another request right now. Reload this page in a few minutes.'];
        }
        $pid = 0;
        try {
            if ($resolved['group'] === 0) {
                $resolved['group'] = $this->store->createProductGroup($prepared['group']['name']);
            }
            if ($resolved['serverGroup'] === 0) {
                $resolved['serverGroup'] = $this->store->createServerGroup($this->serverId, $prepared['serverGroup']['name']);
            }
            $pid = $this->store->addProduct([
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
                ],
            ]);
            $this->store->saveMapping($key, $this->record($p, $prepared, $pid, $now, $p['costs']));
        } catch (\Throwable $e) {
            if ($pid === 0) {
                $this->store->releaseMapping($key);
                return ['level' => 'danger', 'text' => $p['name'] . ' was not created: ' . self::why($e) . '. Nothing was made for it; fix this and run Create again.'];
            }
            return self::halfDone($pid, $p, $e);
        }
        $regions = $p['proxy'] ? '' : ' Regions: ' . implode(', ', $p['labels']) . '.';
        return $this->finishOrReport($pid, $p, $prepared, $now, 'Created ' . $p['name'] . ' as product #' . $pid . ' in ' . $prepared['group']['name'] . '.' . $regions . ' Sold on ' . self::cycleList($p['quote']->cycles()) . '.' . $note);
    }

    /**
     * Everything after the product itself: its prices in every WHMCS currency, its options, a proxy's origin fields.
     * The product was made hidden; only once all of this is written is it marked complete and shown.
     */
    private function finishOrReport(int $pid, array $p, array $prepared, int $now, string $success): array
    {
        try {
            $ctx = $prepared['context'];
            foreach ($this->store->currencies() as $c) {
                $this->store->setProductPricing($pid, $c['id'], $c['id'] === $ctx->sellCurrencyId ? $this->productPrices($p['quote'], $ctx) : self::off());
            }
            $this->options($pid, $p, $ctx, true, true);
            if ($p['proxy']) {
                $this->store->ensureCustomField($pid, 'Origin IP', 'The IPv4 address of your server with us that this proxy protects.');
                $this->store->ensureCustomField($pid, 'Origin Port', 'The port on that server the proxy sends traffic to.');
            }
            $this->store->saveMapping($p['sizeKey'], $this->record($p, $prepared, $pid, $now, $p['costs']) + ['complete' => true]);
            $this->store->setProductHidden($pid, false);
        } catch (\Throwable $e) {
            return self::halfDone($pid, $p, $e);
        }
        return ['level' => 'success', 'text' => $success];
    }

    private static function halfDone(int $pid, array $p, \Throwable $e): array
    {
        return ['level' => 'danger', 'text' => 'Product #' . $pid . ' (' . $p['name'] . ') was made, but setting it up stopped: ' . self::why($e) . '. It stays hidden from your order form. Run Create again to finish it: it will not make a second product.'];
    }

    private static function why(\Throwable $e): string
    {
        return $e instanceof PricingError || $e instanceof ModuleException ? rtrim($e->getMessage(), '.') : 'WHMCS refused a change (' . get_class($e) . ')';
    }

    private function update(array $p, array $prepared, Selection $s, array $row, int $now): array
    {
        $pid = (int) $row['productId'];
        $ctx = $prepared['context'];
        $liveBase = null;
        if (!$s->updatePrices) {
            // The product keeps its live price, which the host may have changed: a new region's extra is measured
            // from it, so base plus extra is never below that region's own sell price (and so never below cost).
            $liveBase = [];
            foreach ($this->store->productPricing($pid, $ctx->sellCurrencyId) as $months => $price) {
                $liveBase[$months] = $price === null ? null : Money::fromStored($price, $ctx->sellCurrency);
            }
        }
        $added = $this->options($pid, $p, $ctx, false, $s->updatePrices, $liveBase);
        $planIds = (is_array($row['planIds'] ?? null) ? $row['planIds'] : []) + $p['planIds'];
        $cost = is_array($row['cost'] ?? null) ? $row['cost'] : [];
        foreach ($p['costs'] as $planId => $byMonths) {
            if ($s->updatePrices || !isset($cost[$planId])) {
                $cost[$planId] = $byMonths;
            }
        }
        $fields = ['planIds' => $planIds, 'cost' => $cost, 'updatedAt' => $now];
        if ($s->updatePrices) {
            $this->store->setProductPricing($pid, $ctx->sellCurrencyId, $this->productPrices($p['quote'], $ctx));
            $fields += ['rule' => $prepared['rule']->toArray(), 'currency' => $ctx->costCurrency, 'currencyId' => $ctx->sellCurrencyId];
        }
        $this->store->saveMapping($p['sizeKey'], $fields);
        $what = $added === [] ? 'nothing new to add' : 'added ' . implode(', ', $added);
        $prices = $s->updatePrices ? 'prices updated' : 'prices left as they are (tick "Update prices on products that already exist" to change them)';
        return ['level' => $added === [] && !$s->updatePrices ? 'info' : 'success', 'text' => $p['name'] . ' is already product #' . $pid . ': ' . $what . '; ' . $prices . '.'];
    }

    /**
     * Makes sure the product's configurable options hold the chosen regions and images. New entries are priced from the
     * quote (against $liveBase, the product's live price, when it keeps that price); existing ones only when $prices.
     * Answers what was added, for the message.
     *
     * @param array<int, ?int>|null $liveBase months => the product's live price in minor units, null for a cycle that is off
     * @return list<string>
     */
    private function options(int $pid, array $p, PriceContext $ctx, bool $new, bool $prices, ?array $liveBase = null): array
    {
        $added = [];
        $multiRegion = !$p['proxy'];
        if (!$multiRegion) {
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
        foreach ($p['planIds'] as $planId) {
            $extra = $p['quote']->delta[$planId] ?? [];
            if ($liveBase !== null) {
                $extra = [];
                foreach ($p['quote']->base as $months => $base) {
                    $sell = $base + ($p['quote']->delta[$planId][$months] ?? 0);
                    $live = $liveBase[$months] ?? null;
                    $extra[$months] = $live === null ? 0 : max(0, $sell - $live);
                }
            }
            $delta = $this->subPrices($extra, $ctx);
            if (!isset($subs[$planId])) {
                $subId = $this->store->createSubOption($planOption, $planId, $p['labels'][$planId], ++$order);
                foreach ($currencies as $c) {
                    $this->store->setSubOptionPricing($subId, $c['id'], $c['id'] === $ctx->sellCurrencyId ? $delta : self::zero());
                }
                if (!$new) {
                    $added[] = $p['labels'][$planId];
                }
            } elseif ($prices) {
                $this->store->setSubOptionPricing($subs[$planId]['id'], $ctx->sellCurrencyId, $delta);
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

    /** @return array<int, ?string> every cycle: the quote's base price, or null (off) */
    private function productPrices(Quote $q, PriceContext $ctx): array
    {
        $out = self::off();
        foreach ($q->base as $months => $minor) {
            $out[$months] = Money::toStored($minor, $ctx->sellCurrency);
        }
        return $out;
    }

    /** @param array<int, int> $delta @return array<int, string> */
    private function subPrices(array $delta, PriceContext $ctx): array
    {
        $out = self::zero();
        foreach ($delta as $months => $minor) {
            $out[$months] = Money::toStored($minor, $ctx->sellCurrency);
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

    private function record(array $p, array $prepared, int $pid, int $now, array $costs): array
    {
        return [
            'productId' => $pid,
            'serverId' => $this->serverId,
            'type' => $p['type'],
            'planIds' => $p['planIds'],
            'currency' => $prepared['context']->costCurrency,
            'currencyId' => $prepared['context']->sellCurrencyId,
            'cost' => $costs,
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
