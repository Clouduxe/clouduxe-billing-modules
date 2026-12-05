<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs;

use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\UsageView;
use WHMCS\Database\Capsule;

/**
 * The module's own storage in the WHMCS database, through WHMCS's Capsule (developers.whmcs.com/advanced/db-interaction):
 *  - mod_clouduxe_services: each WHMCS service's LinkState (the Clouduxe order and service it is tied to, the panel
 *    suspension and the idempotency key generations), as JSON, and the WHMCS server whose token it uses (so a deleted
 *    service can still be terminated);
 *  - mod_clouduxe_settings: this install's id, made once at random, which keeps two WHMCS installs on one Clouduxe
 *    account apart; the address the module was set up at; the secret for the module's own form tokens.
 * It also copies a service's addresses into tblhosting (dedicatedip, assignedips) and its traffic into bwusage/bwlimit,
 * so WHMCS's own pages, searches and emails show them.
 *
 * The API token stays in WHMCS's server settings: it is only ever decrypted to run a hook, never stored here.
 */
final class WhmcsStorage implements LinkStore
{
    public const SERVICES = 'mod_clouduxe_services';
    public const SETTINGS = 'mod_clouduxe_settings';

    private static bool $ready = false;

    /** @param int $serverId the WHMCS server whose token the current hook uses; 0 when not known */
    public function __construct(private readonly int $serverId = 0)
    {
    }

    public static function ensureTables(): void
    {
        if (self::$ready) {
            return;
        }
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::SERVICES)) {
            $schema->create(self::SERVICES, static function ($table): void {
                $table->unsignedInteger('service_id')->primary();
                $table->text('state');
                $table->unsignedInteger('server_id')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        } elseif (!$schema->hasColumn(self::SERVICES, 'server_id')) {
            $schema->table(self::SERVICES, static function ($table): void {
                $table->unsignedInteger('server_id')->nullable();
            });
        }
        if (!$schema->hasTable(self::SETTINGS)) {
            $schema->create(self::SETTINGS, static function ($table): void {
                $table->string('name', 64)->primary();
                $table->string('value', 255);
            });
        }
        self::$ready = true;
    }

    /** This install's id: 12 hex characters, made once and kept. */
    public static function installId(): string
    {
        $id = self::setting('install_id', static fn (): string => bin2hex(random_bytes(6)));
        if (preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) {
            throw new \RuntimeException('The Clouduxe module could not store its install id.');
        }
        return $id;
    }

    /** The secret for the module's own form tokens, made once and kept. */
    public static function formSecret(): string
    {
        return self::setting('form_secret', static fn (): string => FormToken::newSecret());
    }

    /** The address the module recorded, or null. */
    public static function panelAddress(): ?string
    {
        self::ensureTables();
        $v = Capsule::table(self::SETTINGS)->where('name', 'panel_address')->value('value');
        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function recordPanelAddress(string $address): void
    {
        self::ensureTables();
        Capsule::table(self::SETTINGS)->updateOrInsert(['name' => 'panel_address'], ['value' => substr($address, 0, 255)]);
    }

    /** WHMCS's own System URL (General Settings), or an empty string. */
    public static function systemUrl(): string
    {
        if (class_exists('\WHMCS\Config\Setting')) {
            $v = \WHMCS\Config\Setting::getValue('SystemURL');
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        $v = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
        return is_string($v) ? $v : '';
    }

    public function load(PanelRef $ref): LinkState
    {
        self::ensureTables();
        return self::decode(Capsule::table(self::SERVICES)->where('service_id', (int) $ref->serviceId)->value('state'));
    }

    /** Under a row lock: merges what is stored into $state, then writes it (see LinkStore::save). */
    public function save(PanelRef $ref, LinkState $state): void
    {
        self::ensureTables();
        $id = (int) $ref->serviceId;
        Capsule::connection()->transaction(function () use ($id, $state): void {
            $row = Capsule::table(self::SERVICES)->where('service_id', $id)->lockForUpdate()->first(['state', 'server_id']);
            $state->absorb(self::decode($row->state ?? null));
            $values = ['state' => (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')];
            if ($this->serverId > 0) {
                $values['server_id'] = $this->serverId;
            }
            if ($row === null) {
                Capsule::table(self::SERVICES)->insert(['service_id' => $id] + $values);
            } else {
                Capsule::table(self::SERVICES)->where('service_id', $id)->update($values);
            }
        });
    }

    /** The WHMCS server a service's link was last saved with, from the module's own table (it outlives tblhosting). */
    public static function linkedServerId(int $serviceId): ?int
    {
        self::ensureTables();
        $v = Capsule::table(self::SERVICES)->where('service_id', $serviceId)->value('server_id');
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** Whether the module holds a link row for the service. */
    public static function hasLink(int $serviceId): bool
    {
        self::ensureTables();
        return Capsule::table(self::SERVICES)->where('service_id', $serviceId)->exists();
    }

    /**
     * The hook parameters the module needs to run for a WHMCS server: its decrypted Password field (the API token),
     * through WHMCS's DecryptPassword local API. Null when the server is gone or is not a Clouduxe server.
     *
     * @return array{serverid: int, serverpassword: string}|null
     */
    public static function serverParams(int $serverId): ?array
    {
        $row = Capsule::table('tblservers')->where('id', $serverId)->where('type', 'clouduxe')->first(['password']);
        if ($row === null || !function_exists('localAPI')) {
            return null;
        }
        $answer = \localAPI('DecryptPassword', ['password2' => (string) $row->password]);
        $plain = is_array($answer) && ($answer['result'] ?? null) === 'success' ? (string) ($answer['password'] ?? '') : '';
        return $plain === '' ? null : ['serverid' => $serverId, 'serverpassword' => $plain];
    }

    /**
     * A WHMCS service's facts for the hooks: its client, server, product plan, and whether its product uses this module.
     *
     * @return array{userid: int, server: int, packageid: int, clouduxe: bool}|null
     */
    public static function serviceFacts(int $serviceId): ?array
    {
        $row = Capsule::table('tblhosting')
            ->leftJoin('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblhosting.id', $serviceId)
            ->first(['tblhosting.userid', 'tblhosting.server', 'tblhosting.packageid', 'tblproducts.servertype']);
        if ($row === null) {
            return null;
        }
        return ['userid' => (int) $row->userid, 'server' => (int) $row->server, 'packageid' => (int) $row->packageid, 'clouduxe' => $row->servertype === 'clouduxe'];
    }

    /** A product's module settings (configoption1..8), when its module is this one. */
    public static function productOptions(int $productId): ?array
    {
        $row = Capsule::table('tblproducts')->where('id', $productId)->first();
        if ($row === null || ($row->servertype ?? null) !== 'clouduxe') {
            return null;
        }
        $out = [];
        for ($i = 1; $i <= 8; $i++) {
            $out['configoption' . $i] = (string) ($row->{'configoption' . $i} ?? '');
        }
        return $out;
    }

    /**
     * A client's services whose product uses this module, with their server.
     *
     * @return list<array{id: int, server: int}>
     */
    public static function clientModuleServices(int $clientId): array
    {
        $rows = Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblhosting.userid', $clientId)
            ->where('tblproducts.servertype', 'clouduxe')
            ->get(['tblhosting.id', 'tblhosting.server']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'server' => (int) $r->server];
        }
        return $out;
    }

    /** The WHMCS billing cycle of a service ("Monthly", "Annually", ...), or null. */
    public static function billingCycle(int $serviceId): ?string
    {
        $cycle = Capsule::table('tblhosting')->where('id', $serviceId)->value('billingcycle');
        return is_string($cycle) ? $cycle : null;
    }

    /** Copies the server's addresses into the WHMCS service, when they changed. */
    public static function syncAddresses(int $serviceId, ServiceView $view): void
    {
        if ($view->ipv4 === [] && $view->ipv6 === []) {
            return;
        }
        $dedicated = (string) ($view->primaryIpv4() ?? ($view->ipv6[0] ?? ''));
        $assigned = implode("\n", array_values(array_filter(array_merge($view->ipv4, $view->ipv6), static fn (string $ip): bool => $ip !== $dedicated)));
        $row = Capsule::table('tblhosting')->where('id', $serviceId)->first(['dedicatedip', 'assignedips']);
        if ($row !== null && (string) $row->dedicatedip === $dedicated && (string) $row->assignedips === $assigned) {
            return;
        }
        Capsule::table('tblhosting')->where('id', $serviceId)->update(['dedicatedip' => $dedicated, 'assignedips' => $assigned]);
    }

    /** Writes the traffic used this period into the WHMCS service, in MB as WHMCS counts bandwidth. */
    public static function syncUsage(int $serviceId, UsageView $usage): void
    {
        Capsule::table('tblhosting')->where('id', $serviceId)->update([
            'bwusage' => UsageView::toMegabytes($usage->totalBytes()) ?? 0,
            'bwlimit' => UsageView::toMegabytes($usage->allowanceBytes) ?? 0,
            'lastupdate' => Capsule::raw('now()'),
        ]);
    }

    /**
     * The client's other services whose product uses this module: active ones, and with $includeSuspended also
     * suspended ones.
     *
     * @return list<int>
     */
    public static function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        if ($clientId <= 0) {
            return [];
        }
        $ids = Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblhosting.userid', $clientId)
            ->whereIn('tblhosting.domainstatus', $includeSuspended ? ['Active', 'Suspended'] : ['Active'])
            ->where('tblproducts.servertype', 'clouduxe')
            ->where('tblhosting.id', '!=', $excludeServiceId)
            ->pluck('tblhosting.id');
        $out = [];
        foreach ($ids as $id) {
            $out[] = (int) $id;
        }
        return $out;
    }

    /**
     * The services on one WHMCS server that may hold a Clouduxe service.
     *
     * @return list<array{id: int, userid: int}>
     */
    public static function servicesOnServer(int $serverId): array
    {
        $rows = Capsule::table('tblhosting')
            ->where('server', $serverId)
            ->whereIn('domainstatus', ['Active', 'Suspended'])
            ->get(['id', 'userid']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'userid' => (int) $r->userid];
        }
        return $out;
    }

    /** A setting made once by $make and kept; when two requests race, both read back the one that landed. */
    private static function setting(string $name, \Closure $make): string
    {
        self::ensureTables();
        $v = Capsule::table(self::SETTINGS)->where('name', $name)->value('value');
        if (is_string($v) && $v !== '') {
            return $v;
        }
        Capsule::table(self::SETTINGS)->insertOrIgnore(['name' => $name, 'value' => $make()]);
        $v = Capsule::table(self::SETTINGS)->where('name', $name)->value('value');
        if (!is_string($v) || $v === '') {
            throw new \RuntimeException('The Clouduxe module could not store its settings.');
        }
        return $v;
    }

    private static function decode(mixed $json): LinkState
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }
}
