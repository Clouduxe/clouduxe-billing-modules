<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use WHMCS\Database\Capsule;

/**
 * The Store inside a running WHMCS: WHMCS's local API where it has a call (AddProduct), and Capsule for the rest
 * (developers.whmcs.com/advanced/db-interaction). WHMCS has no local API call for configurable options, product
 * groups, server groups or pricing rows, so those are written to WHMCS's own tables, the same rows its admin pages
 * write.
 *
 * The module's own tables:
 *  - mod_clouduxe_catalog: one row per WHMCS server and size made into a product (unique on server_id and size_key),
 *    with its plan ids, the cost when it was made and the pricing rule;
 *  - mod_clouduxe_cache: short-lived copies of what the Clouduxe API answered.
 * Both are kept when the addon is deactivated, so turning it off and on again never loses which products it made.
 * Both are made InnoDB; nonTransactionalTables() tells whether every table a transaction writes can roll back.
 */
final class WhmcsCatalogStore implements Store
{
    public const CATALOG = 'mod_clouduxe_catalog';
    public const CACHE = 'mod_clouduxe_cache';

    /** WHMCS's pricing columns for each Clouduxe cycle. */
    public const CYCLE_COLUMNS = [1 => 'monthly', 3 => 'quarterly', 6 => 'semiannually', 12 => 'annually', 24 => 'biennially', 36 => 'triennially'];

    public const SETUP_COLUMNS = ['msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee'];

    /** WHMCS's value for a cycle that is not offered. */
    public const OFF = '-1.00';

    /** The tables written inside transaction(): their writes are undone on a failure only on InnoDB. */
    public const TRANSACTION_TABLES = ['tblproducts', 'tblpricing', 'tblproductconfiggroups', 'tblproductconfiglinks', 'tblproductconfigoptions',
        'tblproductconfigoptionssub', 'tblcustomfields', self::CATALOG, self::CACHE];

    private static bool $ready = false;

    /** @var array<string, list<string>> */
    private array $columns = [];

    private bool $enginesRead = false;

    /** @var list<string>|null */
    private ?array $nonTransactional = null;

    public static function ensureTables(): void
    {
        if (self::$ready) {
            return;
        }
        $schema = Capsule::schema();
        // Both tables are InnoDB whatever the server's default engine, so a transaction's writes to them roll back.
        if (!$schema->hasTable(self::CATALOG)) {
            $schema->create(self::CATALOG, static function ($table): void {
                $table->engine = 'InnoDB';
                $table->increments('id');
                $table->unsignedInteger('server_id')->default(0);
                $table->string('size_key', 100);
                $table->unsignedInteger('product_id')->default(0);
                $table->string('type', 20)->default('');
                $table->text('plan_ids');
                $table->string('currency', 3)->default('');
                $table->unsignedInteger('currency_id')->default(0);
                $table->text('cost');
                $table->text('rule');
                $table->boolean('complete')->default(false);
                $table->unsignedInteger('claimed_at')->default(0);
                $table->unsignedInteger('updated_at')->default(0);
                $table->text('held')->nullable();
                $table->unique(['server_id', 'size_key']);
            });
        } elseif (!$schema->hasColumn(self::CATALOG, 'held')) {
            // A table made before the column existed.
            $schema->table(self::CATALOG, static function ($table): void {
                $table->text('held')->nullable();
            });
        }
        if (!$schema->hasTable(self::CACHE)) {
            $schema->create(self::CACHE, static function ($table): void {
                $table->engine = 'InnoDB';
                $table->string('name', 150)->primary();
                $table->mediumText('value');
                $table->unsignedInteger('expires_at');
            });
        }
        self::$ready = true;
    }

    /** For tests that swap the database between cases. */
    public static function forgetTables(): void
    {
        self::$ready = false;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The module's own tables

    public function cacheGet(string $name): ?string
    {
        self::ensureTables();
        $v = Capsule::table(self::CACHE)->where('name', $name)->where('expires_at', '>', time())->value('value');
        return is_string($v) ? $v : null;
    }

    public function cachePut(string $name, string $value, int $ttlSeconds): void
    {
        self::ensureTables();
        Capsule::table(self::CACHE)->updateOrInsert(['name' => substr($name, 0, 150)], ['value' => $value, 'expires_at' => time() + $ttlSeconds]);
    }

    public function cacheForget(string $prefix): void
    {
        self::ensureTables();
        Capsule::table(self::CACHE)->where('name', 'like', addcslashes($prefix, '%_\\') . '%')->delete();
    }

    public function mapping(int $serverId, string $sizeKey): ?array
    {
        self::ensureTables();
        $row = $this->row($serverId, $sizeKey)->first();
        return $row === null ? null : self::decodeRow($row);
    }

    public function mappings(int $serverId): array
    {
        self::ensureTables();
        $out = [];
        foreach (Capsule::table(self::CATALOG)->where('server_id', $serverId)->where('product_id', '>', 0)->orderBy('id')->get() as $row) {
            $out[] = self::decodeRow($row);
        }
        return $out;
    }

    public function claim(int $serverId, string $sizeKey, string $type, int $now): bool
    {
        self::ensureTables();
        try {
            Capsule::table(self::CATALOG)->insert([
                'server_id' => $serverId, 'size_key' => $sizeKey, 'product_id' => 0, 'type' => $type,
                'plan_ids' => '{}', 'cost' => '{}', 'rule' => '{}', 'complete' => 0, 'claimed_at' => $now, 'updated_at' => $now,
            ]);
            return true;
        } catch (\Throwable $e) {
            // The unique key on (server_id, size_key) refused it: another row (or request) holds this size.
            if ($this->row($serverId, $sizeKey)->exists()) {
                return false;
            }
            throw $e;
        }
    }

    public function saveMapping(int $serverId, string $sizeKey, array $fields): void
    {
        self::ensureTables();
        $map = ['productId' => 'product_id', 'type' => 'type', 'currency' => 'currency', 'currencyId' => 'currency_id', 'updatedAt' => 'updated_at'];
        $values = [];
        foreach ($map as $field => $column) {
            if (array_key_exists($field, $fields)) {
                $values[$column] = $fields[$field];
            }
        }
        if (array_key_exists('complete', $fields)) {
            $values['complete'] = $fields['complete'] ? 1 : 0;
        }
        foreach (['planIds' => 'plan_ids', 'cost' => 'cost', 'rule' => 'rule', 'held' => 'held'] as $field => $column) {
            if (array_key_exists($field, $fields)) {
                $values[$column] = (string) json_encode($fields[$field], JSON_UNESCAPED_SLASHES);
            }
        }
        if ($values !== []) {
            $this->row($serverId, $sizeKey)->update($values);
        }
    }

    public function lock(int $serverId, string $sizeKey, int $seen, int $now): bool
    {
        self::ensureTables();
        return (int) $this->row($serverId, $sizeKey)->where('claimed_at', $seen)->update(['claimed_at' => $now]) === 1;
    }

    public function unlock(int $serverId, string $sizeKey, int $now): void
    {
        self::ensureTables();
        $this->row($serverId, $sizeKey)->where('claimed_at', $now)->update(['claimed_at' => 0]);
    }

    public function releaseClaim(int $serverId, string $sizeKey, int $claimedAt): bool
    {
        self::ensureTables();
        return (int) $this->row($serverId, $sizeKey)->where('product_id', 0)->where('claimed_at', $claimedAt)->delete() === 1;
    }

    public function releaseMapping(int $serverId, string $sizeKey, int $productId): bool
    {
        self::ensureTables();
        return (int) $this->row($serverId, $sizeKey)->where('product_id', $productId)->delete() === 1;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // WHMCS lookups

    public function servers(): array
    {
        $out = [];
        foreach (Capsule::table('tblservers')->where('type', 'clouduxe')->orderBy('id')->get(['id', 'name', 'disabled']) as $r) {
            if ((int) ($r->disabled ?? 0) === 1) {
                continue;
            }
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name];
        }
        return $out;
    }

    public function serverGroups(int $serverId): array
    {
        $out = [];
        $rows = Capsule::table('tblservergroups')
            ->join('tblservergroupsrel', 'tblservergroupsrel.groupid', '=', 'tblservergroups.id')
            ->where('tblservergroupsrel.serverid', $serverId)
            ->orderBy('tblservergroups.id')
            ->get(['tblservergroups.id', 'tblservergroups.name']);
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name];
        }
        return $out;
    }

    public function createServerGroup(int $serverId, string $name): int
    {
        // filltype 1: add to the least full server (WHMCS's default).
        $id = (int) $this->insertKnown('tblservergroups', ['name' => $name, 'filltype' => 1]);
        Capsule::table('tblservergroupsrel')->insert(['groupid' => $id, 'serverid' => $serverId]);
        return $id;
    }

    public function productGroups(): array
    {
        $out = [];
        foreach (Capsule::table('tblproductgroups')->orderBy('order')->orderBy('id')->get(['id', 'name']) as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name];
        }
        return $out;
    }

    public function createProductGroup(string $name): int
    {
        // WHMCS 8 gives each group a unique slug for its store URLs; older tables have no such column.
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        if (in_array('slug', $this->columnsOf('tblproductgroups'), true) && ($slug === '' || Capsule::table('tblproductgroups')->where('slug', $slug)->exists())) {
            $slug = ($slug === '' ? 'clouduxe' : $slug) . '-' . bin2hex(random_bytes(2));
        }
        $order = (int) Capsule::table('tblproductgroups')->max('order') + 1;
        return (int) $this->insertKnown('tblproductgroups', [
            'name' => $name, 'slug' => $slug, 'headline' => '', 'tagline' => '', 'orderfrmtpl' => '', 'disabledgateways' => '',
            'hidden' => 0, 'order' => $order, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function currencies(): array
    {
        $out = [];
        foreach (Capsule::table('tblcurrencies')->orderBy('id')->get(['id', 'code', 'rate', 'default']) as $r) {
            $out[] = ['id' => (int) $r->id, 'code' => strtoupper((string) $r->code), 'rate' => (string) $r->rate, 'default' => (int) $r->default === 1];
        }
        return $out;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Products

    public function product(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }
        $stock = array_values(array_intersect(['stockcontrol', 'qty'], $this->columnsOf('tblproducts')));
        $r = Capsule::table('tblproducts')->where('id', $productId)->first(array_merge(['name', 'hidden'], $stock));
        if ($r === null) {
            return null;
        }
        $control = $r->stockcontrol ?? 0;
        return ['name' => (string) $r->name, 'hidden' => (int) $r->hidden === 1, 'stockControl' => $control === 'on' || (int) $control === 1, 'qty' => (int) ($r->qty ?? 0)];
    }

    public function setProductStock(int $productId, bool $stockControl, int $qty): void
    {
        $this->updateKnown('tblproducts', $productId, ['stockcontrol' => $stockControl ? 1 : 0, 'qty' => max(0, $qty)]);
    }

    public function addProduct(array $p, \Closure $created): int
    {
        if (!function_exists('localAPI')) {
            throw new PricingError('WHMCS\'s local API is not available here, so no product can be made.');
        }
        $currencies = array_column($this->currencies(), 'id');
        $settings = [];
        foreach (array_unique(array_merge(range(1, 8), [Builder::MARKER_SETTING])) as $i) {
            $settings['configoption' . $i] = (string) ($p['settings'][$i] ?? '');
        }
        // AddProduct (developers.whmcs.com/api-reference/addproduct/). The product is asked for already blocked from
        // orders: hidden, stock control with none in stock, every cycle off. The same is then written directly as
        // well, so it holds whichever fields this WHMCS version's AddProduct takes.
        $pricing = [];
        foreach ($currencies as $id) {
            $pricing[$id] = array_fill_keys(array_values(self::CYCLE_COLUMNS), self::OFF);
        }
        $failed = null;
        try {
            $answer = \localAPI('AddProduct', [
                'type' => $p['type'],
                'gid' => $p['groupId'],
                'name' => $p['name'],
                'description' => $p['description'],
                'paytype' => 'recurring',
                'autosetup' => 'payment',
                'module' => 'clouduxe',
                'servergroupid' => $p['serverGroupId'],
                'hidden' => true,
                'stockcontrol' => true,
                'qty' => 0,
                'pricing' => $pricing,
            ] + $settings);
        } catch (\Throwable $e) {
            $answer = null;
            $failed = $e;
        }
        if (!is_array($answer) || ($answer['result'] ?? null) !== 'success' || (int) ($answer['pid'] ?? 0) <= 0) {
            // AddProduct may have made the product and failed after (a later step, a timeout): a product carrying
            // this very claim's marker is that product, and is taken instead of making a second one.
            $pid = $this->markedProduct((string) ($p['settings'][Builder::MARKER_SETTING] ?? ''));
            if ($pid === null) {
                if ($failed !== null) {
                    throw $failed;
                }
                $why = is_array($answer) && is_string($answer['message'] ?? null) ? $answer['message'] : 'no reason given';
                throw new PricingError('WHMCS did not create the product (' . substr($why, 0, 200) . ')');
            }
        } else {
            $pid = (int) $answer['pid'];
        }
        try {
            $created($pid);
        } finally {
            $this->updateKnown('tblproducts', $pid, [
                'servertype' => 'clouduxe', 'servergroup' => $p['serverGroupId'], 'autosetup' => 'payment', 'paytype' => 'recurring',
                'hidden' => 1, 'retired' => 1, 'stockcontrol' => 1, 'qty' => 0,
            ] + $settings);
            foreach ($currencies as $id) {
                $this->writePricing('product', $pid, $id, [], self::OFF);
            }
        }
        return $pid;
    }

    public function orphanProduct(string $marker, array $planIds, array $serverGroupIds): ?int
    {
        $column = 'configoption' . Builder::MARKER_SETTING;
        if ($marker === '' || $planIds === [] || $serverGroupIds === []) {
            return null;
        }
        $columns = $this->columnsOf('tblproducts');
        if (!in_array($column, $columns, true)) {
            // No column to carry the marker in this WHMCS: nothing can be told apart from a host's own product.
            return null;
        }
        self::ensureTables();
        $recorded = Capsule::table(self::CATALOG)->where('product_id', '>', 0)->pluck('product_id')->all();
        $q = Capsule::table('tblproducts')
            ->where($column, $marker)
            ->where('servertype', 'clouduxe')
            ->whereIn('configoption1', array_values($planIds))
            ->whereIn('servergroup', array_values($serverGroupIds))
            ->where('hidden', 1)
            ->where('stockcontrol', 1)
            ->where('qty', 0)
            ->whereNotIn('id', array_map('intval', $recorded));
        if (in_array('retired', $columns, true)) {
            $q->where('retired', 1);
        }
        $id = $q->orderBy('id', 'desc')->value('id');
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * The product carrying this claim's marker in its marker setting, module clouduxe, in no mapping row: the one an
     * AddProduct call made before it answered an error. Null without a marker, or in a WHMCS with no marker column.
     */
    private function markedProduct(string $marker): ?int
    {
        $column = 'configoption' . Builder::MARKER_SETTING;
        if ($marker === '' || !in_array($column, $this->columnsOf('tblproducts'), true)) {
            return null;
        }
        self::ensureTables();
        $recorded = Capsule::table(self::CATALOG)->where('product_id', '>', 0)->pluck('product_id')->all();
        $id = Capsule::table('tblproducts')->where($column, $marker)->where('servertype', 'clouduxe')
            ->whereNotIn('id', array_map('intval', $recorded))->orderBy('id', 'desc')->value('id');
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public function openProduct(int $productId): void
    {
        $this->updateKnown('tblproducts', $productId, ['hidden' => 0, 'retired' => 0, 'stockcontrol' => 0, 'configoption' . Builder::MARKER_SETTING => '']);
    }

    public function setProductPricing(int $productId, int $currencyId, array $prices): void
    {
        $this->writePricing('product', $productId, $currencyId, $prices, self::OFF);
    }

    public function productPricing(int $productId, int $currencyId): array
    {
        return $this->readPricing('product', $productId, $currencyId);
    }

    public function setProductHidden(int $productId, bool $hidden): void
    {
        Capsule::table('tblproducts')->where('id', $productId)->update(['hidden' => $hidden ? 1 : 0]);
    }

    public function ensureCustomField(int $productId, string $name, string $description): void
    {
        $exists = Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->where('fieldname', $name)->exists();
        if ($exists) {
            return;
        }
        $this->insertKnown('tblcustomfields', [
            'type' => 'product', 'relid' => $productId, 'fieldname' => $name, 'fieldtype' => 'text', 'description' => $description,
            'fieldoptions' => '', 'regexpr' => '', 'adminonly' => '', 'required' => 'on', 'showorder' => 'on', 'showinvoice' => '', 'sortorder' => 0,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Configurable options

    public function configGroup(int $productId): ?int
    {
        $v = Capsule::table('tblproductconfiglinks')->where('pid', $productId)->orderBy('id')->value('gid');
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    public function createConfigGroup(int $productId, string $name): int
    {
        $gid = (int) Capsule::table('tblproductconfiggroups')->insertGetId(['name' => $name, 'description' => 'Made by the Clouduxe admin page.']);
        Capsule::table('tblproductconfiglinks')->insert(['gid' => $gid, 'pid' => $productId]);
        return $gid;
    }

    public function option(int $groupId, string $name): ?int
    {
        $v = Capsule::table('tblproductconfigoptions')->where('gid', $groupId)->where('optionname', $name)->value('id');
        return is_numeric($v) ? (int) $v : null;
    }

    public function createOption(int $groupId, string $name, int $order): int
    {
        // optiontype 1 is a dropdown.
        return (int) $this->insertKnown('tblproductconfigoptions', [
            'gid' => $groupId, 'optionname' => $name, 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => $order, 'hidden' => 0,
        ]);
    }

    public function subOptions(int $optionId): array
    {
        $out = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $optionId)->orderBy('sortorder')->orderBy('id')->get(['id', 'optionname', 'hidden']) as $r) {
            $parts = explode('|', (string) $r->optionname, 2);
            $out[] = ['id' => (int) $r->id, 'value' => trim($parts[0]), 'label' => trim($parts[1] ?? $parts[0]), 'hidden' => (int) $r->hidden === 1];
        }
        return $out;
    }

    public function createSubOption(int $optionId, string $value, string $label, int $order): int
    {
        $label = str_replace('|', ' ', $label);
        return (int) Capsule::table('tblproductconfigoptionssub')->insertGetId(['configid' => $optionId, 'optionname' => $value . '|' . $label, 'sortorder' => $order, 'hidden' => 0]);
    }

    public function setSubOptionHidden(int $subId, bool $hidden): void
    {
        Capsule::table('tblproductconfigoptionssub')->where('id', $subId)->update(['hidden' => $hidden ? 1 : 0]);
    }

    public function setSubOptionPricing(int $subId, int $currencyId, array $prices): void
    {
        $this->writePricing('configoptions', $subId, $currencyId, $prices, '0.00');
    }

    public function subOptionPricing(int $subId, int $currencyId): array
    {
        return $this->readPricing('configoptions', $subId, $currencyId);
    }

    public function transaction(\Closure $work): mixed
    {
        return Capsule::connection()->transaction($work);
    }

    public function nonTransactionalTables(): ?array
    {
        if ($this->enginesRead) {
            return $this->nonTransactional;
        }
        $this->enginesRead = true;
        try {
            $engines = [];
            $rows = Capsule::table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', Capsule::connection()->getDatabaseName())
                ->whereIn('TABLE_NAME', self::TRANSACTION_TABLES)
                ->get(['TABLE_NAME', 'ENGINE']);
            foreach ($rows as $r) {
                $r = array_change_key_case((array) $r, CASE_UPPER);
                $engines[strtolower((string) ($r['TABLE_NAME'] ?? ''))] = (string) ($r['ENGINE'] ?? '');
            }
            if (!isset($engines['tblproducts'], $engines['tblpricing'])) {
                // WHMCS's own tables not found: the engines were not really read.
                return $this->nonTransactional = null;
            }
            $out = [];
            foreach (self::TRANSACTION_TABLES as $t) {
                // A table not made yet (the module's own, before activation) is left out.
                if (isset($engines[$t]) && strcasecmp($engines[$t], 'InnoDB') !== 0) {
                    $out[] = $t;
                }
            }
            return $this->nonTransactional = $out;
        } catch (\Throwable $e) {
            return $this->nonTransactional = null;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------

    /**
     * The tblpricing columns to write: every cycle (a valid price, or $offValue), and the setup fees only for a new row
     * (0.00). An existing row keeps the setup fees the host set.
     *
     * @param array<int, ?string> $prices
     * @return array<string, string>
     */
    public static function pricingColumns(array $prices, string $offValue, bool $newRow): array
    {
        $values = [];
        if ($newRow) {
            foreach (self::SETUP_COLUMNS as $c) {
                $values[$c] = '0.00';
            }
        }
        foreach (self::CYCLE_COLUMNS as $months => $column) {
            $v = $prices[$months] ?? null;
            $values[$column] = is_string($v) && preg_match('/\A\d{1,12}(\.\d{1,2})?\z/', $v) === 1 ? $v : $offValue;
        }
        return $values;
    }

    /** @param array<int, ?string> $prices */
    private function writePricing(string $type, int $relId, int $currencyId, array $prices, string $offValue): void
    {
        $where = ['type' => $type, 'currency' => $currencyId, 'relid' => $relId];
        $q = Capsule::table('tblpricing')->where('type', $type)->where('currency', $currencyId)->where('relid', $relId);
        if ($q->exists()) {
            Capsule::table('tblpricing')->where('type', $type)->where('currency', $currencyId)->where('relid', $relId)->update(self::pricingColumns($prices, $offValue, false));
            return;
        }
        Capsule::table('tblpricing')->insert($where + self::pricingColumns($prices, $offValue, true));
    }

    /** @return array<int, ?string> */
    private function readPricing(string $type, int $relId, int $currencyId): array
    {
        $row = Capsule::table('tblpricing')->where('type', $type)->where('currency', $currencyId)->where('relid', $relId)->first();
        if ($row === null) {
            return [];
        }
        $out = [];
        foreach (self::CYCLE_COLUMNS as $months => $column) {
            $v = (string) ($row->{$column} ?? '');
            $out[$months] = str_starts_with($v, '-') || $v === '' ? null : $v;
        }
        return $out;
    }

    private function row(int $serverId, string $sizeKey): object
    {
        return Capsule::table(self::CATALOG)->where('server_id', $serverId)->where('size_key', $sizeKey);
    }

    /** Inserts only the columns this WHMCS version's table has, and answers the new row's id. */
    private function insertKnown(string $table, array $values): int
    {
        $known = array_intersect_key($values, array_flip($this->columnsOf($table)));
        return (int) Capsule::table($table)->insertGetId($known);
    }

    /** Updates only the columns this WHMCS version's table has (retired and stock control are not in every version). */
    private function updateKnown(string $table, int $id, array $values): void
    {
        $known = array_intersect_key($values, array_flip($this->columnsOf($table)));
        if ($known !== []) {
            Capsule::table($table)->where('id', $id)->update($known);
        }
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= Capsule::schema()->getColumnListing($table);
    }

    private static function decodeRow(object $row): array
    {
        $json = static function (mixed $v): array {
            $d = is_string($v) ? json_decode($v, true) : null;
            return is_array($d) ? $d : [];
        };
        return [
            'id' => (int) $row->id,
            'sizeKey' => (string) $row->size_key,
            'productId' => (int) $row->product_id,
            'serverId' => (int) $row->server_id,
            'type' => (string) $row->type,
            'planIds' => $json($row->plan_ids),
            'currency' => (string) $row->currency,
            'currencyId' => (int) $row->currency_id,
            'cost' => $json($row->cost),
            'rule' => $json($row->rule),
            'complete' => (int) $row->complete === 1,
            'claimedAt' => (int) $row->claimed_at,
            'updatedAt' => (int) $row->updated_at,
            'held' => $json($row->held ?? null),
        ];
    }
}
