<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * Everything the Clouduxe admin page reads and writes in WHMCS. WhmcsCatalogStore is the real one (WHMCS's local API
 * and Capsule); tests use an in-memory fake. Each method is one small step, so the rules live in Builder and Sync.
 *
 * Prices pass through here as WHMCS stores them: decimal strings ("12.99"), with null for a cycle that is off.
 */
interface Store
{
    // ---------------------------------------------------------------------------------------------------------------
    // The module's own tables

    /** A cached value that has not expired, or null. */
    public function cacheGet(string $name): ?string;

    public function cachePut(string $name, string $value, int $ttlSeconds): void;

    /** Forgets every cached value whose name starts with $prefix. */
    public function cacheForget(string $prefix): void;

    /**
     * The mapping row for a size, or null. Row: sizeKey, productId (0 while claimed), serverId, type, planIds (region =>
     * plan id), currency (Clouduxe), currencyId (WHMCS), cost (plan id => months => minor units), rule, claimedAt,
     * complete (true once the product's prices and options are all written).
     */
    public function mapping(string $sizeKey): ?array;

    /** @return list<array> every mapping row with a product */
    public function mappings(): array;

    /**
     * Claims a size before its product is made: inserts its row with productId 0. False when a row for the size exists
     * already (the table's unique key on the size decides, so two requests never both win).
     */
    public function claim(string $sizeKey, int $serverId, string $type, int $now): bool;

    /** Writes the row's other fields (productId, planIds, cost, rule, ...) for a claimed or existing size. */
    public function saveMapping(string $sizeKey, array $fields): void;

    /** Removes a size's row: a claim whose product was never made, or a mapping whose product is gone. */
    public function releaseMapping(string $sizeKey): void;

    // ---------------------------------------------------------------------------------------------------------------
    // WHMCS lookups

    /** @return list<array{id: int, name: string}> WHMCS servers whose module is clouduxe */
    public function servers(): array;

    /** @return list<array{id: int, name: string}> the server groups holding this server */
    public function serverGroups(int $serverId): array;

    /** Makes a server group holding just this server. */
    public function createServerGroup(int $serverId, string $name): int;

    /** @return list<array{id: int, name: string}> */
    public function productGroups(): array;

    public function createProductGroup(string $name): int;

    /** @return list<array{id: int, code: string, rate: string, default: bool}> */
    public function currencies(): array;

    // ---------------------------------------------------------------------------------------------------------------
    // Products

    /** The product's name and hidden flag, or null when it does not exist. @return array{name: string, hidden: bool}|null */
    public function product(int $productId): ?array;

    /**
     * Creates a product with this module's settings, so it behaves like one set up by hand. $p: name, description,
     * groupId, type (server or other), serverGroupId, settings (configoption number => value). The product starts
     * hidden from the order form; Builder shows it once its prices and options are all written.
     *
     * @throws PricingError with WHMCS's reason when it refuses
     */
    public function addProduct(array $p): int;

    /** @param array<int, ?string> $prices months => price, null for a cycle that is off */
    public function setProductPricing(int $productId, int $currencyId, array $prices): void;

    /** @return array<int, ?string> months => price, null for a cycle that is off; empty with no pricing row */
    public function productPricing(int $productId, int $currencyId): array;

    public function setProductHidden(int $productId, bool $hidden): void;

    /** Adds a text custom field to the product, unless one with that name exists. */
    public function ensureCustomField(int $productId, string $name, string $description): void;

    // ---------------------------------------------------------------------------------------------------------------
    // Configurable options

    /** The configurable option group linked to the product, or null. */
    public function configGroup(int $productId): ?int;

    /** Makes a configurable option group and links it to the product. */
    public function createConfigGroup(int $productId, string $name): int;

    /** The id of the option with this name in the group, or null. */
    public function option(int $groupId, string $name): ?int;

    /** Adds a dropdown option to the group. */
    public function createOption(int $groupId, string $name, int $order): int;

    /** @return list<array{id: int, value: string, label: string, hidden: bool}> the option's entries ("value|label") */
    public function subOptions(int $optionId): array;

    public function createSubOption(int $optionId, string $value, string $label, int $order): int;

    public function setSubOptionHidden(int $subId, bool $hidden): void;

    /** @param array<int, string> $prices months => price */
    public function setSubOptionPricing(int $subId, int $currencyId, array $prices): void;

    /** @return array<int, ?string> months => price */
    public function subOptionPricing(int $subId, int $currencyId): array;
}
