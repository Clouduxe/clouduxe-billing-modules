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

    /** Forgets every cached value whose name starts with $prefix (callers end it with ":", so "a:1:" never matches "a:10:"). */
    public function cacheForget(string $prefix): void;

    /**
     * The mapping row for a size of one WHMCS server, or null. Rows are keyed by (server, size): two Clouduxe servers
     * selling the same size each get a product of their own. Row: id (the row's own id), sizeKey, productId (0 while claimed), serverId,
     * type, planIds (region => plan id), currency (Clouduxe), currencyId (WHMCS), cost (plan id => months => minor
     * units), rule, claimedAt (the time a request took the row to work on it, 0 when free), complete (true once the
     * product's prices and options are all written and it is shown), held (what Sync's "Hide sold-out plans" changed,
     * so showing them again undoes exactly that: subs, the Plan entries it hid; product, the product's hidden flag,
     * stock control and quantity before it hid the product).
     *
     * Rows of server 0 are claims Builder holds while it makes a product group or a server group (productId always
     * 0); they never belong to a WHMCS server, so mappings() never lists them.
     */
    public function mapping(int $serverId, string $sizeKey): ?array;

    /** @return list<array> every mapping row of this server with a product */
    public function mappings(int $serverId): array;

    /**
     * Claims a size before its product is made: inserts its row with productId 0 and claimedAt $now. False when a row
     * for the server and size exists already (the table's unique key decides, so two requests never both win).
     */
    public function claim(int $serverId, string $sizeKey, string $type, int $now): bool;

    /** Writes the row's other fields (productId, planIds, cost, rule, complete, ...) for a claimed or existing size. */
    public function saveMapping(int $serverId, string $sizeKey, array $fields): void;

    /**
     * Takes the row to work on it: sets claimedAt to $now only where it still equals $seen, the value the caller read.
     * True for the one request that changed the row; false when another got there first.
     */
    public function lock(int $serverId, string $sizeKey, int $seen, int $now): bool;

    /** Frees the row taken with lock() or claim() at $now (claimedAt back to 0), unless another request took it since. */
    public function unlock(int $serverId, string $sizeKey, int $now): void;

    /** Deletes a claim whose product was never made: only where productId is 0 and claimedAt equals $claimedAt. */
    public function releaseClaim(int $serverId, string $sizeKey, int $claimedAt): bool;

    /** Deletes the row of a product deleted in WHMCS: only where productId still equals $productId. */
    public function releaseMapping(int $serverId, string $sizeKey, int $productId): bool;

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

    /**
     * The product's name, hidden flag and stock control (on or off, and the quantity in stock), or null when it does
     * not exist.
     *
     * @return array{name: string, hidden: bool, stockControl: bool, qty: int}|null
     */
    public function product(int $productId): ?array;

    /** Sets the product's stock control and quantity in stock (on with 0 in stock: WHMCS takes no orders for it). */
    public function setProductStock(int $productId, bool $stockControl, int $qty): void;

    /**
     * Creates a product with this module's settings, so it behaves like one set up by hand. $p: name, description,
     * groupId, type (server or other), serverGroupId, settings (configoption number => value; 1 to 8 are the server
     * module's, Builder::MARKER_SETTING holds the claim marker).
     *
     * The product cannot be ordered from the moment it exists: hidden, retired, stock control on with none in stock,
     * and every cycle in every currency off (-1.00). $created gets the new id as soon as WHMCS answers it, before any
     * other write, so the caller can record it; the settings and the order block are written even when $created
     * throws. When WHMCS answers an error but a product carrying this call's claim marker exists (WHMCS made it, then
     * failed), that product is taken as the one made, never a second.
     *
     * @param \Closure(int): void $created
     * @throws PricingError with WHMCS's reason when it refuses
     */
    public function addProduct(array $p, \Closure $created): int;

    /**
     * A product this module began to make under one claim but never recorded: its marker setting
     * (Builder::MARKER_SETTING) equal to $marker, module clouduxe, its Plan setting one of $planIds, in one of
     * $serverGroupIds, still blocked from orders as addProduct left it (hidden, retired where WHMCS has that column,
     * stock control with none in stock), and in no mapping row. A product the host paused by hand carries no marker
     * and is never answered. The newest such product, or null.
     *
     * @param list<string> $planIds
     * @param list<int>    $serverGroupIds
     */
    public function orphanProduct(string $marker, array $planIds, array $serverGroupIds): ?int;

    /** Lifts addProduct's order block: shown, not retired, no stock control, and the claim marker cleared. */
    public function openProduct(int $productId): void;

    /** @param array<int, ?string> $prices months => price, null for a cycle that is off */
    public function setProductPricing(int $productId, int $currencyId, array $prices): void;

    /** @return array<int, ?string> months => price for every cycle, null for a cycle that is off; empty with no pricing row */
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

    /** @return array<int, ?string> months => price for every cycle; empty with no pricing row */
    public function subOptionPricing(int $subId, int $currencyId): array;

    /**
     * Runs $work in one database transaction: every write in it lands together, or none does when it throws (the
     * exception is passed on). Used for a product's price writes, so customers never see some prices changed and
     * others not.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function transaction(\Closure $work): mixed;

    /**
     * The tables transaction() writes (WHMCS's product, pricing, configurable option and custom field tables, and the
     * module's own) whose engine cannot undo a write: every one that is not InnoDB. Empty when transaction() holds its
     * promise; null when the engines could not be read, which callers treat as not holding it.
     *
     * @return list<string>|null
     */
    public function nonTransactionalTables(): ?array;
}
