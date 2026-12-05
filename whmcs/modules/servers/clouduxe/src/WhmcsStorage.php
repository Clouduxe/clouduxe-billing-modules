<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs;

use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\UsageView;
use WHMCS\Database\Capsule;

/**
 * The module's own storage in the WHMCS database, through WHMCS's Capsule (developers.whmcs.com/advanced/db-interaction):
 *  - mod_clouduxe_services: each WHMCS service's LinkState (the Clouduxe order and service it is tied to, the panel
 *    suspension and the idempotency key generations), as JSON;
 *  - mod_clouduxe_settings: this install's id, made once at random, which keeps two WHMCS installs on one Clouduxe
 *    account apart.
 * It also copies a service's addresses into tblhosting (dedicatedip, assignedips) and its traffic into bwusage/bwlimit,
 * so WHMCS's own pages, searches and emails show them.
 *
 * No secret is ever stored here: the API token stays in WHMCS's server settings.
 */
final class WhmcsStorage implements LinkStore
{
    public const SERVICES = 'mod_clouduxe_services';
    public const SETTINGS = 'mod_clouduxe_settings';

    private static bool $ready = false;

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
                $table->timestamp('updated_at')->nullable();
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
        self::ensureTables();
        $id = Capsule::table(self::SETTINGS)->where('name', 'install_id')->value('value');
        if (is_string($id) && preg_match('/\A[a-f0-9]{12}\z/', $id) === 1) {
            return $id;
        }
        // insertOrIgnore on the primary key: when two requests race, both read back the one that landed.
        Capsule::table(self::SETTINGS)->insertOrIgnore(['name' => 'install_id', 'value' => bin2hex(random_bytes(6))]);
        $id = Capsule::table(self::SETTINGS)->where('name', 'install_id')->value('value');
        if (!is_string($id) || preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) {
            throw new \RuntimeException('The Clouduxe module could not store its install id.');
        }
        return $id;
    }

    public function load(PanelRef $ref): LinkState
    {
        self::ensureTables();
        $json = Capsule::table(self::SERVICES)->where('service_id', (int) $ref->serviceId)->value('state');
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }

    public function save(PanelRef $ref, LinkState $state): void
    {
        self::ensureTables();
        Capsule::table(self::SERVICES)->updateOrInsert(
            ['service_id' => (int) $ref->serviceId],
            ['state' => (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')],
        );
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
     * The client's other active services whose product uses this module.
     *
     * @return list<int>
     */
    public static function clientServiceIds(int $clientId, int $excludeServiceId): array
    {
        if ($clientId <= 0) {
            return [];
        }
        $ids = Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblhosting.userid', $clientId)
            ->where('tblhosting.domainstatus', 'Active')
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
}
