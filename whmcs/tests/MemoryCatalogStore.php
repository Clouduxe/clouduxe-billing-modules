<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\WhmcsCatalog\Builder;
use Clouduxe\BillingModules\WhmcsCatalog\Store;

/**
 * A Store in memory that behaves like WHMCS's tables:
 *  - mod_clouduxe_catalog refuses a second row for the same server and size, and its conditional writes (lock,
 *    releaseClaim, releaseMapping) change a row only when it still holds the value the caller read;
 *  - tblpricing keeps every cycle, with -1.00 for a product cycle that is off and setup fees that a later price write
 *    keeps; reading it answers every cycle;
 *  - a new product is blocked from orders (hidden, retired, none in stock, every cycle off in every currency).
 *
 * Any call can be made to fail: $failAt maps a method name to the call number (1 for the first call) that throws.
 *
 * Two WHMCS servers (1 and 2, each with a server group) and two currencies (INR, the default, and USD) are set up.
 */
final class MemoryCatalogStore implements Store
{
    public array $cache = [];
    /** @var array<string, array> "server:size" => row */
    public array $catalog = [];
    public array $servers = [['id' => 1, 'name' => 'Clouduxe'], ['id' => 2, 'name' => 'Second account']];
    /** @var array<int, list<array{id: int, name: string}>> */
    public array $serverGroupsByServer = [1 => [['id' => 4, 'name' => 'Clouduxe servers']], 2 => [['id' => 5, 'name' => 'Second account servers']]];
    public array $productGroups = [['id' => 2, 'name' => 'Cloud servers']];
    public array $currencies = [
        ['id' => 1, 'code' => 'INR', 'rate' => '1.00000', 'default' => true],
        ['id' => 2, 'code' => 'USD', 'rate' => '0.01200', 'default' => false],
    ];
    /** @var array<int, array{name: string, hidden: bool, retired: bool, stockcontrol: bool, qty: int, type: string, groupId: int, serverGroupId: int, settings: array, description: string, module: string}> */
    public array $products = [];
    /** @var array<string, array{setup: array<int, string>, cycles: array<int, string>}> "type:relid:currency" => the tblpricing row */
    public array $pricing = [];
    public array $configGroups = [];
    public array $configLinks = [];
    public array $options = [];
    public array $subs = [];
    public array $customFields = [];
    public int $nextId = 100;
    /** mod_clouduxe_catalog's own auto-increment id */
    public int $nextRowId = 0;
    public int $now = 1_800_000_000;
    /** @var array<string, int> method => the call number that throws */
    public array $failAt = [];
    /** @var array<string, \Throwable> method => what its failAt call throws (a RuntimeException when not given) */
    public array $failWith = [];
    /** @var array<string, int> method => calls so far */
    public array $calls = [];
    /** @var list<string>|null what nonTransactionalTables() answers: [] for InnoDB everywhere */
    public ?array $nonTransactional = [];

    private const CYCLES = [1, 3, 6, 12, 24, 36];

    /** @var list<string> every write, in order, as "method:first argument" */
    public array $writes = [];

    private function hit(string $method, mixed $first = null): void
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
        if (preg_match('/\A(set|create|add|open|save|ensure|claim|lock|unlock|release)/', $method) === 1) {
            $this->writes[] = $method . ($first === null ? '' : ':' . (is_scalar($first) ? (string) $first : json_encode($first)));
        }
        if (($this->failAt[$method] ?? 0) === $this->calls[$method]) {
            throw $this->failWith[$method] ?? new \RuntimeException('Simulated WHMCS failure in ' . $method);
        }
    }

    private static function key(int $serverId, string $sizeKey): string
    {
        return $serverId . ':' . $sizeKey;
    }

    public function cacheGet(string $name): ?string
    {
        $this->hit(__FUNCTION__);
        $e = $this->cache[$name] ?? null;
        return $e !== null && $e['expires'] > $this->now ? $e['value'] : null;
    }

    public function cachePut(string $name, string $value, int $ttlSeconds): void
    {
        $this->hit(__FUNCTION__);
        $this->cache[$name] = ['value' => $value, 'expires' => $this->now + $ttlSeconds];
    }

    public function cacheForget(string $prefix): void
    {
        $this->hit(__FUNCTION__);
        foreach (array_keys($this->cache) as $k) {
            if (str_starts_with((string) $k, $prefix)) {
                unset($this->cache[$k]);
            }
        }
    }

    public function mapping(int $serverId, string $sizeKey): ?array
    {
        $this->hit(__FUNCTION__);
        return $this->catalog[self::key($serverId, $sizeKey)] ?? null;
    }

    public function mappings(int $serverId): array
    {
        $this->hit(__FUNCTION__);
        return array_values(array_filter($this->catalog, static fn (array $r): bool => $r['serverId'] === $serverId && $r['productId'] > 0));
    }

    public function claim(int $serverId, string $sizeKey, string $type, int $now): bool
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (isset($this->catalog[$k])) {
            return false;
        }
        $this->catalog[$k] = ['id' => ++$this->nextRowId, 'sizeKey' => $sizeKey, 'productId' => 0, 'serverId' => $serverId, 'type' => $type, 'planIds' => [], 'currency' => '', 'currencyId' => 0, 'cost' => [], 'rule' => [], 'complete' => false, 'claimedAt' => $now, 'updatedAt' => $now, 'held' => []];
        return true;
    }

    public function saveMapping(int $serverId, string $sizeKey, array $fields): void
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (!isset($this->catalog[$k])) {
            return;
        }
        // Stored as JSON in WHMCS: round-trip so no object or int-key quirk survives that would not survive there.
        $fields = json_decode((string) json_encode($fields), true);
        unset($fields['id'], $fields['serverId'], $fields['sizeKey'], $fields['claimedAt']);
        $this->catalog[$k] = array_replace($this->catalog[$k], $fields);
    }

    public function lock(int $serverId, string $sizeKey, int $seen, int $now): bool
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (!isset($this->catalog[$k]) || $this->catalog[$k]['claimedAt'] !== $seen) {
            return false;
        }
        $this->catalog[$k]['claimedAt'] = $now;
        return true;
    }

    public function unlock(int $serverId, string $sizeKey, int $now): void
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (isset($this->catalog[$k]) && $this->catalog[$k]['claimedAt'] === $now) {
            $this->catalog[$k]['claimedAt'] = 0;
        }
    }

    public function releaseClaim(int $serverId, string $sizeKey, int $claimedAt): bool
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (!isset($this->catalog[$k]) || $this->catalog[$k]['productId'] !== 0 || $this->catalog[$k]['claimedAt'] !== $claimedAt) {
            return false;
        }
        unset($this->catalog[$k]);
        return true;
    }

    public function releaseMapping(int $serverId, string $sizeKey, int $productId): bool
    {
        $this->hit(__FUNCTION__);
        $k = self::key($serverId, $sizeKey);
        if (!isset($this->catalog[$k]) || $this->catalog[$k]['productId'] !== $productId) {
            return false;
        }
        unset($this->catalog[$k]);
        return true;
    }

    public function servers(): array
    {
        $this->hit(__FUNCTION__);
        return $this->servers;
    }

    public function serverGroups(int $serverId): array
    {
        $this->hit(__FUNCTION__);
        return $this->serverGroupsByServer[$serverId] ?? [];
    }

    public function createServerGroup(int $serverId, string $name): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        $this->serverGroupsByServer[$serverId][] = ['id' => $id, 'name' => $name];
        return $id;
    }

    public function productGroups(): array
    {
        $this->hit(__FUNCTION__);
        return $this->productGroups;
    }

    public function createProductGroup(string $name): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        $this->productGroups[] = ['id' => $id, 'name' => $name];
        return $id;
    }

    public function currencies(): array
    {
        $this->hit(__FUNCTION__);
        return $this->currencies;
    }

    public function product(int $productId): ?array
    {
        $this->hit(__FUNCTION__);
        $p = $this->products[$productId] ?? null;
        return $p === null ? null : ['name' => $p['name'], 'hidden' => $p['hidden'], 'stockControl' => $p['stockcontrol'], 'qty' => $p['qty']];
    }

    public function setProductStock(int $productId, bool $stockControl, int $qty): void
    {
        $this->hit(__FUNCTION__, $productId);
        $this->products[$productId]['stockcontrol'] = $stockControl;
        $this->products[$productId]['qty'] = $qty;
    }

    public function addProduct(array $p, \Closure $created): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        // As AddProduct is asked: hidden, stock control with none in stock, the Plan setting already there.
        $this->products[$id] = ['name' => $p['name'], 'hidden' => true, 'retired' => false, 'stockcontrol' => true, 'qty' => 0, 'type' => $p['type'], 'groupId' => $p['groupId'], 'serverGroupId' => $p['serverGroupId'], 'settings' => $p['settings'], 'description' => $p['description'], 'module' => 'clouduxe'];
        try {
            $created($id);
        } finally {
            $this->products[$id]['retired'] = true;
            foreach ($this->currencies as $c) {
                $this->writePricing('product:' . $id . ':' . $c['id'], [], '-1.00');
            }
        }
        return $id;
    }

    public function orphanProduct(string $marker, array $planIds, array $serverGroupIds): ?int
    {
        $this->hit(__FUNCTION__);
        $recorded = array_column($this->catalog, 'productId');
        $found = null;
        foreach ($this->products as $id => $p) {
            if ($marker !== '' && ($p['settings'][Builder::MARKER_SETTING] ?? '') === $marker
                && $p['module'] === 'clouduxe' && in_array($p['settings'][1] ?? '', $planIds, true) && in_array($p['serverGroupId'], $serverGroupIds, true)
                && $p['hidden'] && $p['retired'] && $p['stockcontrol'] && $p['qty'] === 0 && !in_array($id, $recorded, true)) {
                $found = max($found ?? 0, $id);
            }
        }
        return $found;
    }

    public function openProduct(int $productId): void
    {
        $this->hit(__FUNCTION__);
        $this->products[$productId]['hidden'] = false;
        $this->products[$productId]['retired'] = false;
        $this->products[$productId]['stockcontrol'] = false;
        $this->products[$productId]['settings'][Builder::MARKER_SETTING] = '';
    }

    /** Whether a customer could order the product, as WHMCS's cart decides. */
    public function orderable(int $productId, int $currencyId = 1): bool
    {
        $p = $this->products[$productId] ?? null;
        if ($p === null || $p['retired'] || ($p['stockcontrol'] && $p['qty'] <= 0)) {
            return false;
        }
        return array_filter($this->productPricing($productId, $currencyId), static fn (?string $v): bool => $v !== null) !== [];
    }

    public function setProductPricing(int $productId, int $currencyId, array $prices): void
    {
        $this->hit(__FUNCTION__);
        $this->writePricing('product:' . $productId . ':' . $currencyId, $prices, '-1.00');
    }

    public function productPricing(int $productId, int $currencyId): array
    {
        $this->hit(__FUNCTION__);
        return $this->readPricing('product:' . $productId . ':' . $currencyId);
    }

    public function setProductHidden(int $productId, bool $hidden): void
    {
        $this->hit(__FUNCTION__);
        $this->products[$productId]['hidden'] = $hidden;
    }

    public function ensureCustomField(int $productId, string $name, string $description): void
    {
        $this->hit(__FUNCTION__);
        $this->customFields[$productId][$name] = $description;
    }

    public function configGroup(int $productId): ?int
    {
        $this->hit(__FUNCTION__);
        return $this->configLinks[$productId] ?? null;
    }

    public function createConfigGroup(int $productId, string $name): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        $this->configGroups[$id] = $name;
        $this->configLinks[$productId] = $id;
        return $id;
    }

    public function option(int $groupId, string $name): ?int
    {
        $this->hit(__FUNCTION__);
        foreach ($this->options as $id => $o) {
            if ($o['gid'] === $groupId && $o['name'] === $name) {
                return $id;
            }
        }
        return null;
    }

    public function createOption(int $groupId, string $name, int $order): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        $this->options[$id] = ['gid' => $groupId, 'name' => $name, 'order' => $order];
        return $id;
    }

    public function subOptions(int $optionId): array
    {
        $this->hit(__FUNCTION__);
        $out = [];
        foreach ($this->subs as $id => $s) {
            if ($s['configid'] === $optionId) {
                $out[] = ['id' => $id, 'value' => $s['value'], 'label' => $s['label'], 'hidden' => $s['hidden']];
            }
        }
        return $out;
    }

    public function createSubOption(int $optionId, string $value, string $label, int $order): int
    {
        $this->hit(__FUNCTION__);
        $id = ++$this->nextId;
        $this->subs[$id] = ['configid' => $optionId, 'value' => $value, 'label' => $label, 'order' => $order, 'hidden' => false];
        return $id;
    }

    public function setSubOptionHidden(int $subId, bool $hidden): void
    {
        $this->hit(__FUNCTION__);
        $this->subs[$subId]['hidden'] = $hidden;
    }

    public function setSubOptionPricing(int $subId, int $currencyId, array $prices): void
    {
        $this->hit(__FUNCTION__);
        $this->writePricing('configoptions:' . $subId . ':' . $currencyId, $prices, '0.00');
    }

    public function subOptionPricing(int $subId, int $currencyId): array
    {
        $this->hit(__FUNCTION__);
        return $this->readPricing('configoptions:' . $subId . ':' . $currencyId);
    }

    /** @var int transactions that ended in a rollback */
    public int $rollbacks = 0;

    private const TABLES = ['cache', 'catalog', 'productGroups', 'serverGroupsByServer', 'products', 'pricing', 'configGroups', 'configLinks', 'options', 'subs', 'customFields', 'nextId', 'nextRowId'];

    /** Like a database transaction: when $work throws, every table is put back as it was before it began. */
    public function transaction(\Closure $work): mixed
    {
        $this->hit(__FUNCTION__);
        $before = [];
        foreach (self::TABLES as $t) {
            $before[$t] = $this->{$t};
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            foreach ($before as $t => $v) {
                $this->{$t} = $v;
            }
            $this->rollbacks++;
            throw $e;
        }
    }

    public function nonTransactionalTables(): ?array
    {
        $this->hit(__FUNCTION__);
        return $this->nonTransactional;
    }

    /** As WhmcsCatalogStore writes tblpricing: every cycle, a new row's setup fees 0.00, an existing row's kept. */
    private function writePricing(string $key, array $prices, string $off): void
    {
        $row = $this->pricing[$key] ?? ['setup' => array_fill_keys(self::CYCLES, '0.00'), 'cycles' => []];
        foreach (self::CYCLES as $m) {
            $v = $prices[$m] ?? null;
            $row['cycles'][$m] = is_string($v) && preg_match('/\A\d{1,12}(\.\d{1,2})?\z/', $v) === 1 ? $v : $off;
        }
        $this->pricing[$key] = $row;
    }

    /** @return array<int, ?string> */
    private function readPricing(string $key): array
    {
        if (!isset($this->pricing[$key])) {
            return [];
        }
        $out = [];
        foreach (self::CYCLES as $m) {
            $v = $this->pricing[$key]['cycles'][$m];
            $out[$m] = str_starts_with($v, '-') ? null : $v;
        }
        return $out;
    }

    /** The "value|Label" entries of a product's option, as WHMCS would show them. @return list<string> */
    public function optionEntries(int $productId, string $optionName): array
    {
        $gid = $this->configLinks[$productId] ?? null;
        $oid = null;
        foreach ($this->options as $id => $o) {
            if ($o['gid'] === $gid && $o['name'] === $optionName) {
                $oid = $id;
            }
        }
        $out = [];
        foreach ($this->subs as $s) {
            if ($oid !== null && $s['configid'] === $oid) {
                $out[] = $s['value'] . '|' . $s['label'];
            }
        }
        return $out;
    }

    public function subId(int $productId, string $value): ?int
    {
        $gid = $this->configLinks[$productId] ?? null;
        foreach ($this->subs as $id => $s) {
            $o = $this->options[$s['configid']] ?? null;
            if ($o !== null && $o['gid'] === $gid && $o['name'] === 'Plan' && $s['value'] === $value) {
                return $id;
            }
        }
        return null;
    }
}
