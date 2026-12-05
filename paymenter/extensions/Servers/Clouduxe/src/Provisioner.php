<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\UsageView;

/**
 * The Paymenter side of the extension, without Laravel: turns a Paymenter service, its product settings and its
 * checkout values into core calls. The Clouduxe extension class feeds it and turns its answers into what Paymenter
 * expects (exceptions for the admin, notifications and action lists for your customer).
 *
 * Product settings (getProductConfig):
 *  plan              the Clouduxe plan id; it carries the region (vps-nvme-4-mumbai)
 *  image             the image id for new servers (ubuntu-24.04)
 *  cycle             "match" (the plan's own billing period) or 1, 3, 6, 12, 24, 36 months
 *  hostname_domain   used when the customer's hostname is not a full name: srv<service id>.<domain>
 *  proxy_profile     set for a DDoS-protected proxy product (it marks the product as a proxy)
 *  proxy_ports       tcp:25565, udp:27015-27030
 *  customer_rebuild  lets customers reset the root password
 *
 * Select-type configurable options whose environment variable is "plan" or "os" override the plan and the image.
 * Your customer enters the hostname, and for a proxy the origin, at checkout.
 */
final class Provisioner
{
    public const PANEL = 'paymenter';

    public const CHECKOUT_HOSTNAME = 'hostname';
    public const CHECKOUT_ORIGIN_IP = 'origin_ip';
    public const CHECKOUT_ORIGIN_PORT = 'origin_port';

    /** Your customer's buttons on the service page: extension method => [power action, label]. */
    public const CUSTOMER_BUTTONS = [
        'cxRestart' => ['restart', 'Restart'],
        'cxBoot' => ['boot', 'Boot'],
        'cxShutdown' => ['shutdown', 'Shut down'],
        'cxPoweroff' => ['poweroff', 'Power off'],
    ];

    private const PLAN_OPTION_NAMES = ['plan', 'clouduxe_plan'];
    private const IMAGE_OPTION_NAMES = ['os', 'operating_system', 'image'];

    public function __construct(
        private readonly ServiceManager $manager,
        private readonly Panel $panel,
        private readonly string $installId,
    ) {
    }

    public function ref(int|string $serviceId, int|string|null $userId): PanelRef
    {
        return new PanelRef(self::PANEL, $this->installId, (string) (int) $serviceId, $userId === null ? null : (string) (int) $userId);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /**
     * Orders the server for a service. Paymenter runs this as a queued job once the service is paid (or at once for
     * a free one), and again when an admin triggers "Create server".
     *
     * @param array{period: mixed, unit: mixed, type: mixed} $billing the service plan's billing period, unit and type
     * @param array<string, mixed> $settings the product settings
     * @param array<string, mixed> $options select-type configurable options, by environment variable
     * @param array<string, mixed> $checkout the values your customer entered at checkout
     */
    public function create(int $serviceId, int $userId, array $billing, array $settings, array $options, array $checkout): Outcome
    {
        $ref = $this->ref($serviceId, $userId);
        return $this->manager->create($ref, $this->spec($serviceId, $userId, $billing, $settings, $options, $checkout));
    }

    public function suspend(int $serviceId, int $userId): Outcome
    {
        return $this->manager->suspend($this->ref($serviceId, $userId));
    }

    public function unsuspend(int $serviceId, int $userId): Outcome
    {
        return $this->manager->unsuspend($this->ref($serviceId, $userId));
    }

    public function terminate(int $serviceId, int $userId): Outcome
    {
        return $this->manager->terminate($this->ref($serviceId, $userId));
    }

    /**
     * An upgrade: Paymenter has already moved the service to the new product (and options). The plan is the new
     * product's, or its "plan" option. Nothing is sent when the Clouduxe service is already on that plan.
     */
    public function upgrade(int $serviceId, int $userId, array $settings, array $options): Outcome
    {
        $ref = $this->ref($serviceId, $userId);
        $planId = self::planId($settings, $options);
        $view = $this->manager->details($ref);
        if ($view !== null && $view->planId !== null && $view->planId === $planId) {
            return new Outcome('Already on the plan ' . $planId . ' on Clouduxe: nothing to change.', '');
        }
        return $this->manager->changePlan($ref, $planId);
    }

    /** Your customer's button. Power only, plus a password reset when the product allows it. */
    public function customerAction(int $serviceId, int $userId, array $settings, string $name): Outcome
    {
        $ref = $this->ref($serviceId, $userId);
        if ($name === 'reset_password') {
            if (!self::customerRebuild($settings)) {
                throw ModuleException::refused('Customer password reset is off for this product.', 'This action is not available for your service. Please contact support.');
            }
            return $this->manager->resetPassword($ref, true);
        }
        if (!in_array($name, ServiceManager::POWER_ACTIONS, true)) {
            throw ModuleException::refused('Unknown action.', 'This action is not available for your service.');
        }
        return $this->manager->power($ref, $name, true);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The service page

    /**
     * Your customer's service page, as Paymenter's action list: text rows, then buttons. Never throws: a failed
     * read becomes a single status row.
     *
     * @return list<array<string, string>>
     */
    public function actions(int $serviceId, int $userId, array $settings): array
    {
        $ref = $this->ref($serviceId, $userId);
        try {
            $view = $this->manager->details($ref);
        } catch (\Throwable $e) {
            $this->log('details', $serviceId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
            return [self::text('Status', 'Details are not available right now. Please try again later.')];
        }
        if ($view === null) {
            return [self::text('Status', 'Your server is being set up.')];
        }
        $out = [];
        foreach ($view->customerFields() as $label => $value) {
            $out[] = self::text($label, $value);
        }
        if ($view->hasServer && $view->isActive()) {
            try {
                $usage = $this->manager->usage($ref);
                if ($usage !== null) {
                    $out[] = self::text('Traffic this period', UsageView::human($usage->totalBytes()) . ' of ' . ($usage->allowanceBytes === null ? 'unmetered' : UsageView::human($usage->allowanceBytes)));
                }
            } catch (\Throwable $e) {
                $this->log('usage', $serviceId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
            }
        }
        if ($view->isActive() && !$view->panelSuspended && $view->hasServer) {
            foreach (self::CUSTOMER_BUTTONS as $function => [, $label]) {
                $out[] = ['type' => 'button', 'label' => $label, 'function' => $function];
            }
            if (self::customerRebuild($settings)) {
                $out[] = ['type' => 'button', 'label' => 'Reset root password', 'function' => 'cxResetPassword'];
            }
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
    // Mapping Paymenter data

    public static function planId(array $settings, array $options = []): string
    {
        return self::option($options, self::PLAN_OPTION_NAMES) ?? trim((string) ($settings['plan'] ?? ''));
    }

    public static function imageId(array $settings, array $options = []): ?string
    {
        $id = self::option($options, self::IMAGE_OPTION_NAMES) ?? trim((string) ($settings['image'] ?? ''));
        return $id === '' ? null : $id;
    }

    public static function isProxy(array $settings): bool
    {
        return trim((string) ($settings['proxy_profile'] ?? '')) !== '';
    }

    public static function customerRebuild(array $settings): bool
    {
        $v = $settings['customer_rebuild'] ?? '';
        return $v === true || in_array(strtolower(trim((string) $v)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * The Clouduxe cycle: "match" follows the service plan's billing period and unit (1 month, 1 year, ...).
     *
     * @param array{period: mixed, unit: mixed, type: mixed} $billing
     */
    public static function cycle(array $settings, array $billing): int
    {
        $type = (string) ($billing['type'] ?? 'recurring');
        $period = $billing['period'] ?? null;
        $unit = isset($billing['unit']) ? (string) $billing['unit'] : null;
        $months = $type === 'recurring' ? BillingCycle::fromUnit(is_int($period) || is_string($period) ? $period : null, $unit) : null;
        $name = $type === 'recurring' ? trim((is_scalar($period) ? (string) $period : '') . ' ' . (string) $unit) : $type;
        return BillingCycle::resolve((string) ($settings['cycle'] ?? 'match'), $name, $months);
    }

    public function spec(int $serviceId, int $userId, array $billing, array $settings, array $options, array $checkout): OrderSpec
    {
        $cycle = self::cycle($settings, $billing);
        $label = 'Paymenter service ' . $serviceId;
        if (self::isProxy($settings)) {
            // Your customer types the origin in at checkout, so it is checked to be one of this same user's own
            // active Clouduxe servers in this Paymenter before it is ever sent.
            $own = [];
            foreach ($this->panel->clientServiceIds($userId, $serviceId) as $id) {
                $own[] = $this->ref($id, $userId);
            }
            $origin = $this->manager->ownOrigin(
                $own,
                is_scalar($checkout[self::CHECKOUT_ORIGIN_IP] ?? null) ? (string) $checkout[self::CHECKOUT_ORIGIN_IP] : '',
                is_scalar($checkout[self::CHECKOUT_ORIGIN_PORT] ?? null) ? (string) $checkout[self::CHECKOUT_ORIGIN_PORT] : '',
            );
            return new OrderSpec(
                planId: self::planId($settings, $options),
                billingCycleMonths: $cycle,
                label: $label,
                profile: trim((string) $settings['proxy_profile']),
                ports: OrderSpec::parsePorts((string) ($settings['proxy_ports'] ?? '')),
                origin: $origin,
            );
        }
        $entered = is_scalar($checkout[self::CHECKOUT_HOSTNAME] ?? null) ? trim((string) $checkout[self::CHECKOUT_HOSTNAME]) : '';
        return new OrderSpec(
            planId: self::planId($settings, $options),
            billingCycleMonths: $cycle,
            hostname: Hostname::choose($entered, (string) $serviceId, (string) ($settings['hostname_domain'] ?? '')),
            imageId: self::imageId($settings, $options),
            label: $label,
        );
    }

    /** Logs the facts of a call, never Paymenter's settings or properties (they hold customer input). */
    public function log(string $action, int $serviceId, string $response, bool $success): void
    {
        $this->panel->log($action, (array) Redactor::scrub(['service_id' => $serviceId]), Redactor::maskTokens($response), $success);
    }

    private static function option(array $options, array $names): ?string
    {
        foreach ($options as $k => $v) {
            if (is_string($k) && in_array(strtolower(trim($k)), $names, true) && is_scalar($v)) {
                $v = trim((string) $v);
                return $v === '' ? null : $v;
            }
        }
        return null;
    }

    /** @return array{type: string, label: string, text: string} */
    private static function text(string $label, string $text): array
    {
        return ['type' => 'text', 'label' => $label, 'text' => $text];
    }
}
