<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter;

use App\Models\Service;
use App\Models\Setting;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The extension's storage in Paymenter's own tables, through its models:
 *  - each service's LinkState (the Clouduxe order and service it is tied to, the panel suspension and the idempotency
 *    key generations) is a service property, "clouduxe_link", as JSON. Paymenter keeps service properties apart from
 *    your customer: checkout only stores the fields the extension declares, and properties are not shown on the
 *    client area;
 *  - this install's id is a global setting, "clouduxe_install_id", made once at random. It keeps two Paymenter
 *    installs on one Clouduxe account apart;
 *  - the address this Paymenter ran at when the extension was set up is a global setting, "clouduxe_panel_address".
 *    A copy of the database at another address shares the install id, so changes pause there until an admin
 *    confirms the move.
 *
 * No secret is ever stored here: the API token stays in the server's encrypted settings.
 */
final class PaymenterStorage implements LinkStore, Panel
{
    public const LINK_KEY = 'clouduxe_link';
    public const INSTALL_KEY = 'clouduxe_install_id';
    public const ADDRESS_KEY = 'clouduxe_panel_address';
    public const EXTENSION = 'Clouduxe';

    public function installId(): string
    {
        $id = $this->readInstallId();
        if ($id !== null) {
            return $id;
        }
        Setting::query()->firstOrCreate(
            ['key' => self::INSTALL_KEY, 'settingable_type' => null, 'settingable_id' => null],
            ['value' => bin2hex(random_bytes(6))],
        );
        $id = $this->readInstallId();
        if ($id === null) {
            throw new \RuntimeException('The Clouduxe extension could not store its install id.');
        }
        return $id;
    }

    public function load(PanelRef $ref): LinkState
    {
        $json = Service::query()->find((int) $ref->serviceId)?->properties()->where('key', self::LINK_KEY)->value('value');
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }

    /**
     * Saves under a lock on the service's own row, merged with what another request saved since this one loaded
     * (LinkState::absorb), so a job and an admin action at the same moment never drop each other's ids. Locking the
     * service row, not the property, also covers the first save, when there is no property row yet.
     */
    public function save(PanelRef $ref, LinkState $state): void
    {
        DB::transaction(static function () use ($ref, $state): void {
            $service = Service::query()->lockForUpdate()->find((int) $ref->serviceId);
            if ($service === null) {
                throw new \RuntimeException('The Paymenter service ' . (int) $ref->serviceId . ' no longer exists.');
            }
            $json = $service->properties()->where('key', self::LINK_KEY)->value('value');
            $data = is_string($json) ? json_decode($json, true) : null;
            $state->absorb(LinkState::fromArray(is_array($data) ? $data : []));
            $service->properties()->updateOrCreate(
                ['key' => self::LINK_KEY],
                ['name' => 'Clouduxe link', 'value' => (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES)],
            );
        });
    }

    /** The address (APP_URL, normalized) this Paymenter ran at when the extension was set up, or null. */
    public function panelAddress(): ?string
    {
        $v = Setting::query()->whereNull('settingable_type')->where('key', self::ADDRESS_KEY)->orderBy('id')->value('value');
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function recordPanelAddress(string $address): void
    {
        Setting::query()->updateOrCreate(
            ['key' => self::ADDRESS_KEY, 'settingable_type' => null, 'settingable_id' => null],
            ['value' => substr($address, 0, 255)],
        );
    }

    public function clientServiceIds(int $userId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        if ($userId <= 0) {
            return [];
        }
        $ids = Service::query()
            ->where('user_id', $userId)
            ->whereIn('status', $includeSuspended ? [Service::STATUS_ACTIVE, 'suspended'] : [Service::STATUS_ACTIVE])
            ->where('id', '!=', $excludeServiceId)
            ->whereHas('product.server', static fn ($q) => $q->where('extension', self::EXTENSION))
            ->pluck('id');
        $out = [];
        foreach ($ids as $id) {
            $out[] = (int) $id;
        }
        return $out;
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        try {
            $context = ['action' => $action] + $data + ['response' => $response];
            $success ? Log::info('Clouduxe', $context) : Log::warning('Clouduxe', $context);
        } catch (\Throwable) {
            // A log write that fails must not turn a finished action into an error.
        }
    }

    private function readInstallId(): ?string
    {
        $id = Setting::query()->whereNull('settingable_type')->where('key', self::INSTALL_KEY)->orderBy('id')->value('value');
        return is_string($id) && preg_match('/\A[a-f0-9]{12}\z/', $id) === 1 ? $id : null;
    }
}
