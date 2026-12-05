<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\WhmcsCatalog\Store;

/**
 * A Store in memory, shaped like WHMCS's tables. Like the real mod_clouduxe_catalog, it refuses a second row for the
 * same size key, so the idempotency tests mean something.
 */
final class MemoryCatalogStore implements Store
{
    public array $cache = [];
    public array $catalog = [];
    public array $servers = [['id' => 1, 'name' => 'Clouduxe']];
    /** @var array<int, list<array{id: int, name: string}>> */
    public array $serverGroupsByServer = [1 => [['id' => 4, 'name' => 'Clouduxe servers']]];
    public array $productGroups = [['id' => 2, 'name' => 'Cloud servers']];
    public array $currencies = [
        ['id' => 1, 'code' => 'INR', 'rate' => '1.00000', 'default' => true],
        ['id' => 2, 'code' => 'USD', 'rate' => '0.01200', 'default' => false],
    ];
    /** @var array<int, array{name: string, hidden: bool, type: string, groupId: int, serverGroupId: int, settings: array, description: string}> */
    public array $products = [];
    /** @var array<string, array<int, ?string>> "type:relid:currency" => months => price */
    public array $pricing = [];
    public array $configGroups = [];
    public array $configLinks = [];
    public array $options = [];
    public array $subs = [];
    public array $customFields = [];
    public int $nextId = 100;
    public int $now = 1_800_000_000;
    /** @var string|null the method that throws once, for failure tests */
    public ?string $failOn = null;

    private function fail(string $method): void
    {
        if ($this->failOn === $method) {
            $this->failOn = null;
            throw new \RuntimeException('Simulated WHMCS failure in ' . $method);
        }
    }

    public function cacheGet(string $name): ?string
    {
        $e = $this->cache[$name] ?? null;
        return $e !== null && $e['expires'] > $this->now ? $e['value'] : null;
    }

    public function cachePut(string $name, string $value, int $ttlSeconds): void
    {
        $this->cache[$name] = ['value' => $value, 'expires' => $this->now + $ttlSeconds];
    }

    public function cacheForget(string $prefix): void
    {
        foreach (array_keys($this->cache) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset($this->cache[$k]);
            }
        }
    }

    public function mapping(string $sizeKey): ?array
    {
        return $this->catalog[$sizeKey] ?? null;
    }

    public function mappings(): array
    {
        return array_values(array_filter($this->catalog, static fn (array $r): bool => $r['productId'] > 0));
    }

    public function claim(string $sizeKey, int $serverId, string $type, int $now): bool
    {
        if (isset($this->catalog[$sizeKey])) {
            return false;
        }
        $this->catalog[$sizeKey] = ['sizeKey' => $sizeKey, 'productId' => 0, 'serverId' => $serverId, 'type' => $type, 'planIds' => [], 'currency' => '', 'currencyId' => 0, 'cost' => [], 'rule' => [], 'complete' => false, 'claimedAt' => $now, 'updatedAt' => $now];
        return true;
    }

    public function saveMapping(string $sizeKey, array $fields): void
    {
        if (!isset($this->catalog[$sizeKey])) {
            return;
        }
        // Stored as JSON in WHMCS: round-trip so no object or int-key quirk survives that would not survive there.
        $fields = json_decode((string) json_encode($fields), true);
        $this->catalog[$sizeKey] = array_replace($this->catalog[$sizeKey], $fields);
    }

    public function releaseMapping(string $sizeKey): void
    {
        unset($this->catalog[$sizeKey]);
    }

    public function servers(): array
    {
        return $this->servers;
    }

    public function serverGroups(int $serverId): array
    {
        return $this->serverGroupsByServer[$serverId] ?? [];
    }

    public function createServerGroup(int $serverId, string $name): int
    {
        $id = ++$this->nextId;
        $this->serverGroupsByServer[$serverId][] = ['id' => $id, 'name' => $name];
        return $id;
    }

    public function productGroups(): array
    {
        return $this->productGroups;
    }

    public function createProductGroup(string $name): int
    {
        $id = ++$this->nextId;
        $this->productGroups[] = ['id' => $id, 'name' => $name];
        return $id;
    }

    public function currencies(): array
    {
        return $this->currencies;
    }

    public function product(int $productId): ?array
    {
        $p = $this->products[$productId] ?? null;
        return $p === null ? null : ['name' => $p['name'], 'hidden' => $p['hidden']];
    }

    public function addProduct(array $p): int
    {
        $this->fail('addProduct');
        $id = ++$this->nextId;
        $this->products[$id] = ['name' => $p['name'], 'hidden' => true, 'type' => $p['type'], 'groupId' => $p['groupId'], 'serverGroupId' => $p['serverGroupId'], 'settings' => $p['settings'], 'description' => $p['description'], 'module' => 'clouduxe'];
        return $id;
    }

    public function setProductPricing(int $productId, int $currencyId, array $prices): void
    {
        $this->fail('setProductPricing');
        $this->pricing['product:' . $productId . ':' . $currencyId] = $prices;
    }

    public function productPricing(int $productId, int $currencyId): array
    {
        return $this->pricing['product:' . $productId . ':' . $currencyId] ?? [];
    }

    public function setProductHidden(int $productId, bool $hidden): void
    {
        $this->products[$productId]['hidden'] = $hidden;
    }

    public function ensureCustomField(int $productId, string $name, string $description): void
    {
        $this->customFields[$productId][$name] = $description;
    }

    public function configGroup(int $productId): ?int
    {
        return $this->configLinks[$productId] ?? null;
    }

    public function createConfigGroup(int $productId, string $name): int
    {
        $id = ++$this->nextId;
        $this->configGroups[$id] = $name;
        $this->configLinks[$productId] = $id;
        return $id;
    }

    public function option(int $groupId, string $name): ?int
    {
        foreach ($this->options as $id => $o) {
            if ($o['gid'] === $groupId && $o['name'] === $name) {
                return $id;
            }
        }
        return null;
    }

    public function createOption(int $groupId, string $name, int $order): int
    {
        $id = ++$this->nextId;
        $this->options[$id] = ['gid' => $groupId, 'name' => $name, 'order' => $order];
        return $id;
    }

    public function subOptions(int $optionId): array
    {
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
        $id = ++$this->nextId;
        $this->subs[$id] = ['configid' => $optionId, 'value' => $value, 'label' => $label, 'order' => $order, 'hidden' => false];
        return $id;
    }

    public function setSubOptionHidden(int $subId, bool $hidden): void
    {
        $this->subs[$subId]['hidden'] = $hidden;
    }

    public function setSubOptionPricing(int $subId, int $currencyId, array $prices): void
    {
        $this->pricing['configoptions:' . $subId . ':' . $currencyId] = $prices;
    }

    public function subOptionPricing(int $subId, int $currencyId): array
    {
        return $this->pricing['configoptions:' . $subId . ':' . $currencyId] ?? [];
    }

    /** The "value|Label" entries of a product's option, as WHMCS would show them. @return list<string> */
    public function optionEntries(int $productId, string $optionName): array
    {
        $gid = $this->configGroup($productId);
        $oid = $gid === null ? null : $this->option($gid, $optionName);
        return $oid === null ? [] : array_map(static fn (array $s): string => $s['value'] . '|' . $s['label'], $this->subOptions($oid));
    }

    public function subId(int $productId, string $value): ?int
    {
        $gid = $this->configGroup($productId);
        $oid = $gid === null ? null : $this->option($gid, 'Plan');
        foreach ($oid === null ? [] : $this->subOptions($oid) as $s) {
            if ($s['value'] === $value) {
                return $s['id'];
            }
        }
        return null;
    }
}
