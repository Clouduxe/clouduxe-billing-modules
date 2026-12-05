<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\UsageView;

/**
 * The Blesta side of the module, without Blesta itself: turns Blesta's service, package and form data into core
 * calls. The Clouduxe class (clouduxe.php) feeds it and turns its answers and ModuleExceptions into Blesta's
 * service fields, Input errors and views.
 *
 * Package meta (set on the package's module tab):
 *  plan              the Clouduxe plan id; it carries the region (vps-nvme-4-mumbai)
 *  image             the image id for new servers (ubuntu-24.04)
 *  cycle             "match" (the service's own term and period) or 1, 3, 6, 12, 24, 36 months
 *  hostname_domain   used when the customer's hostname is not a full name: srv<service id>.<domain>
 *  proxy_profile     set for a DDoS-protected proxy package (it marks the package as a proxy)
 *  proxy_ports       tcp:25565, udp:27015-27030
 *  customer_rebuild  "true" lets customers reinstall and reset the password
 *
 * Configurable options, by their option name: "plan" overrides the plan, "os" the image. Your customer enters the
 * hostname, and for a proxy the origin, on the order form; they are stored as the service fields below.
 */
final class Provisioner
{
    public const PANEL = 'blesta';

    public const FIELD_HOSTNAME = 'clouduxe_hostname';
    public const FIELD_ORIGIN_IP = 'clouduxe_origin_ip';
    public const FIELD_ORIGIN_PORT = 'clouduxe_origin_port';

    /** The service fields this module keeps, all entered at order. Clouduxe ids live in the module's own table. */
    public const FIELDS = [self::FIELD_HOSTNAME, self::FIELD_ORIGIN_IP, self::FIELD_ORIGIN_PORT];

    public const ADMIN_ACTIONS = ['boot', 'restart', 'shutdown', 'poweroff', 'reinstall', 'reset_password', 'refresh'];
    public const CLIENT_ACTIONS = ['boot', 'restart', 'shutdown', 'poweroff', 'reinstall', 'reset_password'];

    private const PLAN_OPTION_NAMES = ['plan', 'clouduxe_plan'];
    private const IMAGE_OPTION_NAMES = ['os', 'operating_system', 'image'];

    public function __construct(
        private readonly ServiceManager $manager,
        private readonly Panel $panel,
        private readonly string $installId,
    ) {
    }

    public function ref(int|string $serviceId, int|string|null $clientId): PanelRef
    {
        return new PanelRef(self::PANEL, $this->installId, (string) (int) $serviceId, $clientId === null ? null : (string) (int) $clientId);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /**
     * Orders the server for a service Blesta is activating.
     *
     * Blesta passes the service id to addService only when it activates a service that already exists (a paid
     * pending order, or an admin activating a pending service). A service an admin adds as active straight away has
     * no id yet, and the id is what keeps a retried order from being placed twice, so that case is refused with the
     * way round it.
     *
     * @param array<string, mixed> $vars addService's $vars (service_id, client_id, pricing_id, configoptions, fields)
     * @param array<string, mixed> $meta the package meta
     * @param list<array{id: mixed, term: mixed, period: mixed}> $pricing the package's pricing rows
     */
    public function create(array $vars, array $meta, array $pricing): Outcome
    {
        $serviceId = (int) ($vars['service_id'] ?? 0);
        if ($serviceId < 1) {
            throw ModuleException::refused(
                'Clouduxe: add this service as Pending, then activate it (or untick Use module). Blesta gives a service its id only once it is saved, and the module ties every Clouduxe order to that id so a retried order is never placed twice.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'service_id_missing',
            );
        }
        $clientId = (int) ($vars['client_id'] ?? 0);
        $ref = $this->ref($serviceId, $clientId > 0 ? $clientId : null);
        return $this->manager->create($ref, $this->spec($serviceId, $clientId, $vars, $meta, $pricing));
    }

    public function suspend(int $serviceId, int $clientId): Outcome
    {
        return $this->manager->suspend($this->ref($serviceId, $clientId));
    }

    public function unsuspend(int $serviceId, int $clientId): Outcome
    {
        return $this->manager->unsuspend($this->ref($serviceId, $clientId));
    }

    public function cancel(int $serviceId, int $clientId): Outcome
    {
        return $this->manager->terminate($this->ref($serviceId, $clientId));
    }

    /**
     * A package change: the new package's plan, or the service's "plan" configurable option when it has one. Nothing
     * is sent when the Clouduxe service is already on that plan.
     */
    public function changePackage(int $serviceId, int $clientId, array $metaTo, array $configOptions = []): Outcome
    {
        $ref = $this->ref($serviceId, $clientId);
        $planId = self::planId($metaTo, $configOptions);
        $view = $this->manager->details($ref);
        if ($view !== null && $view->planId !== null && $view->planId === $planId) {
            return new Outcome('Already on the plan ' . $planId . ' on Clouduxe: nothing to change.', '');
        }
        return $this->manager->changePlan($ref, $planId);
    }

    /**
     * An edit of the service. Blesta sends a change of configurable options here, not to changeServicePackage, so a
     * new "plan" option becomes a plan change. Anything else in an edit does not touch Clouduxe. Answers null when
     * nothing was sent to Clouduxe.
     */
    public function edit(int $serviceId, int $clientId, array $meta, array $configOptions): ?Outcome
    {
        $chosen = self::configurable($configOptions, self::PLAN_OPTION_NAMES);
        if ($chosen === null) {
            return null;
        }
        $ref = $this->ref($serviceId, $clientId);
        $view = $this->manager->details($ref);
        if ($view === null || $view->planId === null || $view->planId === $chosen) {
            return null;
        }
        return $this->manager->changePlan($ref, $chosen);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Actions from the service tabs

    public function adminAction(int $serviceId, int $clientId, string $name): Outcome
    {
        $ref = $this->ref($serviceId, $clientId);
        switch ($name) {
            case 'reinstall':
                $view = $this->manager->details($ref);
                $image = $view?->imageId;
                if ($image === null) {
                    throw ModuleException::refused('The current operating system is not known, so it cannot be reinstalled from here.', ErrorCatalog::CUSTOMER_GENERIC);
                }
                return $this->manager->reinstall($ref, $image, $view->hostname);
            case 'reset_password':
                return $this->manager->resetPassword($ref);
            case 'refresh':
                $view = $this->manager->details($ref);
                return new Outcome($view === null ? 'Not ordered yet.' : 'Details refreshed: ' . $view->statusLabel() . '.', '');
            default:
                if (!in_array($name, ServiceManager::POWER_ACTIONS, true)) {
                    throw ModuleException::refused('Unknown action.', ErrorCatalog::CUSTOMER_GENERIC);
                }
                return $this->manager->power($ref, $name);
        }
    }

    /** Your customer's action. Reinstall and password reset run only when the package allows them. */
    public function clientAction(int $serviceId, int $clientId, array $meta, string $name, string $imageId = ''): Outcome
    {
        $ref = $this->ref($serviceId, $clientId);
        if (in_array($name, ['reinstall', 'reset_password'], true) && !self::customerRebuild($meta)) {
            throw ModuleException::refused('Customer reinstall and password reset are off for this package.', 'This action is not available for your service. Please contact support.');
        }
        return match ($name) {
            'reinstall' => $this->manager->reinstall($ref, $imageId, null, true),
            'reset_password' => $this->manager->resetPassword($ref, true),
            'boot', 'restart', 'shutdown', 'poweroff' => $this->manager->power($ref, $name, true),
            default => throw ModuleException::refused('Unknown action.', 'This action is not available for your service.'),
        };
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Views

    /**
     * What a service page shows. Never throws: a failed read becomes a message. Every value is plain text; the views
     * escape it.
     *
     * @return array{ready: bool, message: ?string, status: string, fields: array<string, string>, canPower: bool,
     *               canRebuild: bool, images: array<string, string>, usage: ?array<string, ?string>}
     */
    public function view(int $serviceId, int $clientId, array $meta, bool $customer, bool $extras = true): array
    {
        $out = ['ready' => false, 'message' => null, 'status' => 'Not set up yet', 'fields' => [], 'canPower' => false, 'canRebuild' => false, 'images' => [], 'usage' => null];
        $ref = $this->ref($serviceId, $clientId);
        try {
            $view = $this->manager->details($ref);
        } catch (ModuleException $e) {
            $this->log('details', $serviceId, $e->getMessage(), false);
            $out['message'] = $customer ? $e->customerMessage : $e->getMessage();
            return $out;
        } catch (\Throwable $e) {
            $this->log('details', $serviceId, 'Unexpected ' . get_class($e), false);
            $out['message'] = $customer ? ErrorCatalog::CUSTOMER_GENERIC : 'Clouduxe: the service details could not be read. See the module log.';
            return $out;
        }
        if ($view === null) {
            $out['message'] = $customer ? null : 'Not ordered on Clouduxe yet. Activating the service orders it.';
            return $out;
        }
        $canAct = $view->isActive() && !$view->panelSuspended && $view->hasServer;
        $out['ready'] = true;
        $out['status'] = $view->statusLabel();
        $out['fields'] = $customer ? $view->customerFields() : $view->adminFields();
        $out['canPower'] = $canAct;
        $out['canRebuild'] = $canAct && ($customer ? self::customerRebuild($meta) : true);
        if (!$extras) {
            return $out;
        }
        // The extras are best effort: a failed read leaves them out and keeps the page.
        try {
            if ($customer && $out['canRebuild']) {
                $out['images'] = $this->manager->images($ref);
            }
            if ($view->hasServer && $view->isActive()) {
                $usage = $this->manager->usage($ref);
                if ($usage !== null) {
                    $out['usage'] = [
                        'used' => UsageView::human($usage->totalBytes()),
                        'allowance' => $usage->allowanceBytes === null ? 'Unmetered' : UsageView::human($usage->allowanceBytes),
                        'periodEnd' => $usage->periodEnd,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $this->log('details', $serviceId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
        }
        return $out;
    }

    public function testConnection(): Outcome
    {
        return $this->manager->testConnection();
    }

    /** @return array<string, string> plan id => label */
    public function planChoices(): array
    {
        return $this->manager->planChoices();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Mapping Blesta data

    public static function planId(array $meta, array $configOptions = []): string
    {
        return self::configurable($configOptions, self::PLAN_OPTION_NAMES) ?? trim((string) ($meta['plan'] ?? ''));
    }

    public static function imageId(array $meta, array $configOptions = []): ?string
    {
        $id = self::configurable($configOptions, self::IMAGE_OPTION_NAMES) ?? trim((string) ($meta['image'] ?? ''));
        return $id === '' ? null : $id;
    }

    public static function isProxy(array $meta): bool
    {
        return trim((string) ($meta['proxy_profile'] ?? '')) !== '';
    }

    public static function customerRebuild(array $meta): bool
    {
        return in_array(strtolower(trim((string) ($meta['customer_rebuild'] ?? ''))), ['true', '1', 'yes', 'on'], true);
    }

    /**
     * The Clouduxe cycle for the service's pricing: "match" follows its term and period (1 month, 1 year, ...).
     *
     * @param list<array{id: mixed, term: mixed, period: mixed}> $pricing
     */
    public static function cycle(array $meta, array $pricing, mixed $pricingId): int
    {
        $term = null;
        $period = null;
        foreach ($pricing as $p) {
            if ((string) ($p['id'] ?? '') === (string) $pricingId) {
                $term = $p['term'] ?? null;
                $period = isset($p['period']) ? (string) $p['period'] : null;
                break;
            }
        }
        $months = BillingCycle::fromUnit(is_int($term) || is_string($term) ? $term : null, $period);
        $name = $period === null ? 'unknown' : trim((is_scalar($term) ? (string) $term : '') . ' ' . $period);
        return BillingCycle::resolve((string) ($meta['cycle'] ?? 'match'), $name, $months);
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $meta
     * @param list<array{id: mixed, term: mixed, period: mixed}> $pricing
     */
    public function spec(int $serviceId, int $clientId, array $vars, array $meta, array $pricing): OrderSpec
    {
        $options = is_array($vars['configoptions'] ?? null) ? $vars['configoptions'] : [];
        $cycle = self::cycle($meta, $pricing, $vars['pricing_id'] ?? null);
        $label = 'Blesta service ' . $serviceId;
        if (self::isProxy($meta)) {
            // Your customer types the origin in at order, so it is checked to be one of this same client's own
            // active Clouduxe servers in this Blesta before it is ever sent.
            $own = [];
            foreach ($this->panel->clientServiceIds($clientId, $serviceId) as $id) {
                $own[] = $this->ref($id, $clientId);
            }
            $origin = $this->manager->ownOrigin(
                $own,
                is_scalar($vars[self::FIELD_ORIGIN_IP] ?? null) ? (string) $vars[self::FIELD_ORIGIN_IP] : '',
                is_scalar($vars[self::FIELD_ORIGIN_PORT] ?? null) ? (string) $vars[self::FIELD_ORIGIN_PORT] : '',
            );
            return new OrderSpec(
                planId: self::planId($meta, $options),
                billingCycleMonths: $cycle,
                label: $label,
                profile: trim((string) $meta['proxy_profile']),
                ports: OrderSpec::parsePorts((string) ($meta['proxy_ports'] ?? '')),
                origin: $origin,
            );
        }
        $entered = is_scalar($vars[self::FIELD_HOSTNAME] ?? null) ? trim((string) $vars[self::FIELD_HOSTNAME]) : '';
        return new OrderSpec(
            planId: self::planId($meta, $options),
            billingCycleMonths: $cycle,
            hostname: Hostname::choose($entered, (string) $serviceId, (string) ($meta['hostname_domain'] ?? '')),
            imageId: self::imageId($meta, $options),
            label: $label,
        );
    }

    /** The service fields to keep: only what was entered at order, cleaned. */
    public static function fields(array $vars): array
    {
        $out = [];
        foreach (self::FIELDS as $key) {
            $v = $vars[$key] ?? null;
            $v = is_scalar($v) ? trim((string) $v) : null;
            if ($v !== null) {
                $v = function_exists('mb_substr') ? mb_substr($v, 0, 253) : substr($v, 0, 253);
            }
            $out[] = ['key' => $key, 'value' => $v, 'encrypted' => 0];
        }
        return $out;
    }

    private static function configurable(array $options, array $names): ?string
    {
        foreach ($options as $k => $v) {
            if (is_string($k) && in_array(strtolower(trim($k)), $names, true) && is_scalar($v)) {
                $v = trim((string) $v);
                return $v === '' ? null : $v;
            }
        }
        return null;
    }

    /** Logs the facts of a call, never Blesta's whole $vars (they hold customer details). */
    public function log(string $action, int $serviceId, string $response, bool $success): void
    {
        $this->panel->log($action, (array) Redactor::scrub(['service_id' => $serviceId]), Redactor::maskTokens($response), $success);
    }
}
