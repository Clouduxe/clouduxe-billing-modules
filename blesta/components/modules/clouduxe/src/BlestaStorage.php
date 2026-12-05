<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta;

use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;

/**
 * The module's own storage in the Blesta database, through Blesta's Record component:
 *  - clouduxe_services: each Blesta service's LinkState (the Clouduxe order and service it is tied to, the panel
 *    suspension and the idempotency key generations), as JSON. It is a table of its own, not service fields, because
 *    Blesta saves service fields only when a module method ends without errors, and the module must keep an order id
 *    it learnt even when the call then fails;
 *  - clouduxe_settings: this install's id, made once at random, which keeps two Blesta installs on one Clouduxe
 *    account apart; the address the module was set up at; the secret for the module's own form tokens.
 *
 * No secret of yours is ever stored here: the API token stays in the module row's encrypted meta.
 */
final class BlestaStorage implements LinkStore
{
    public const SERVICES = 'clouduxe_services';
    public const SETTINGS = 'clouduxe_settings';

    /**
     * @param \Closure(): object $record makes a fresh Blesta Record for each query
     */
    public function __construct(private readonly \Closure $record, private readonly int $moduleId)
    {
    }

    /** Creates the two tables when they are missing. Safe to run again. */
    public function createTables(): void
    {
        ($this->record)()
            ->setField('service_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setField('state', ['type' => 'text'])
            ->setField('updated_at', ['type' => 'datetime', 'is_null' => true, 'default' => null])
            ->setKey(['service_id'], 'primary')
            ->create(self::SERVICES, true);
        ($this->record)()
            ->setField('name', ['type' => 'varchar', 'size' => 64])
            ->setField('value', ['type' => 'varchar', 'size' => 255])
            ->setKey(['name'], 'primary')
            ->create(self::SETTINGS, true);
    }

    public function dropTables(): void
    {
        ($this->record)()->drop(self::SERVICES, true);
        ($this->record)()->drop(self::SETTINGS, true);
    }

    /** This install's id: 12 hex characters, made once and kept. */
    public function installId(): string
    {
        $id = $this->madeOnce('install_id', static fn (): string => bin2hex(random_bytes(6)));
        if (preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) {
            throw new \RuntimeException('The Clouduxe module could not store its install id. Reinstall the module so its tables are created.');
        }
        return $id;
    }

    /** The secret for the module's own form tokens, made once and kept. */
    public function formSecret(): string
    {
        return $this->madeOnce('form_secret', static fn (): string => FormToken::newSecret());
    }

    /** The address the module recorded, or null. */
    public function panelAddress(): ?string
    {
        return $this->setting('panel_address');
    }

    public function recordPanelAddress(string $address): void
    {
        $value = substr($address, 0, 255);
        ($this->record)()
            ->duplicate('value', '=', $value)
            ->insert(self::SETTINGS, ['name' => 'panel_address', 'value' => $value]);
    }

    public function load(PanelRef $ref): LinkState
    {
        $row = ($this->record)()->select(['state'])->from(self::SERVICES)->where('service_id', '=', (int) $ref->serviceId)->fetch();
        return self::decode(is_object($row) ? ($row->state ?? null) : null);
    }

    /** In a transaction, under a row lock: merges what is stored into $state, then writes it (see LinkStore::save). */
    public function save(PanelRef $ref, LinkState $state): void
    {
        $id = (int) $ref->serviceId;
        $r = ($this->record)();
        $r->begin();
        try {
            $row = $r->query('SELECT `state` FROM `' . self::SERVICES . '` WHERE `service_id` = ? FOR UPDATE', $id)->fetch();
            $state->absorb(self::decode(is_object($row) ? ($row->state ?? null) : null));
            $json = (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES);
            $now = date('Y-m-d H:i:s');
            $r->query(
                'INSERT INTO `' . self::SERVICES . '` (`service_id`, `state`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `state` = VALUES(`state`), `updated_at` = VALUES(`updated_at`)',
                $id,
                $json,
                $now,
            );
            $r->commit();
        } catch (\Throwable $e) {
            $r->rollBack();
            throw $e;
        }
    }

    /**
     * The client's other services whose package uses this module: active ones, and with $includeSuspended also
     * suspended ones.
     *
     * @return list<int>
     */
    public function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        if ($clientId <= 0) {
            return [];
        }
        $rows = ($this->record)()
            ->select(['services.id'])
            ->from('services')
            ->innerJoin('package_pricing', 'package_pricing.id', '=', 'services.pricing_id', false)
            ->innerJoin('packages', 'packages.id', '=', 'package_pricing.package_id', false)
            ->where('services.client_id', '=', $clientId)
            ->where('services.status', 'in', $includeSuspended ? ['active', 'suspended'] : ['active'])
            ->where('packages.module_id', '=', $this->moduleId)
            ->where('services.id', '!=', $excludeServiceId)
            ->fetchAll();
        $out = [];
        foreach ((array) $rows as $r) {
            $out[] = (int) $r->id;
        }
        return $out;
    }

    private function madeOnce(string $name, \Closure $make): string
    {
        $v = $this->setting($name);
        if ($v !== null) {
            return $v;
        }
        try {
            ($this->record)()->insert(self::SETTINGS, ['name' => $name, 'value' => $make()]);
        } catch (\Throwable) {
            // Another request stored it first: read back the one that landed.
        }
        $v = $this->setting($name);
        if ($v === null) {
            throw new \RuntimeException('The Clouduxe module could not store its settings. Reinstall the module so its tables are created.');
        }
        return $v;
    }

    private function setting(string $name): ?string
    {
        $row = ($this->record)()->select(['value'])->from(self::SETTINGS)->where('name', '=', $name)->fetch();
        return is_object($row) && is_string($row->value ?? null) && $row->value !== '' ? $row->value : null;
    }

    private static function decode(mixed $json): LinkState
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }
}
