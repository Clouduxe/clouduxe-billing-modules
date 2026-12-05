<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OptionChoice;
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
 *  allowed_plans     other plan ids a "plan" configurable option may choose
 *  allowed_images    other image ids an "os" configurable option may choose
 *
 * A select or radio configurable option whose environment variable is "plan" or "os" overrides the plan or the
 * image, but only with the product's own value or one on its allow-list. Any other option type is refused.
 * Your customer enters the hostname, and for a proxy the origin, at checkout.
 */
final class Provisioner
{
    public const PANEL = 'paymenter';

    /** The option types whose values an admin defines; only these may choose a plan or an image. */
    public const SELECT_TYPES = ['select', 'radio'];

    /** After this long with nothing on Clouduxe, the service page stops saying "being set up". */
    public const DELAYED_AFTER_SECONDS = 6 * 3600;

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
     * @param array<string, mixed>  $options     configurable options, by environment variable
     * @param array<string, mixed>  $checkout    the values your customer entered at checkout
     * @param array<string, string> $optionTypes the options' types, by environment variable
     */
    public function create(int $serviceId, int $userId, array $billing, array $settings, array $options, array $checkout, array $optionTypes = []): Outcome
    {
        $ref = $this->ref($serviceId, $userId);
        // The spec is built only when an order is really sent, so a re-run on a linked service never re-checks it.
        return $this->manager->create($ref, fn (): OrderSpec => $this->spec($serviceId, $userId, $billing, $settings, $options, $checkout, $optionTypes));
    }

    public function suspend(int $serviceId, int $userId): Outcome
    {
        return $this->manager->suspend($this->ref($serviceId, $userId));
    }

    public function unsuspend(int $serviceId, int $userId): Outcome
    {
        return $this->manager->unsuspend($this->ref($serviceId, $userId), $this->ownServices($serviceId, $userId));
    }

    public function terminate(int $serviceId, int $userId): Outcome
    {
        return $this->manager->terminate($this->ref($serviceId, $userId));
    }

    /**
     * An upgrade: Paymenter has already moved the service to the new product (and options), and has no hook before
     * that, so a refusal here says so and asks the admin to move the service back. The plan is the new product's, or
     * its "plan" option. Nothing is sent when the Clouduxe service is already on that plan.
     *
     * @param array<string, string> $optionTypes
     */
    public function upgrade(int $serviceId, int $userId, array $settings, array $options, array $optionTypes = []): Outcome
    {
        $ref = $this->ref($serviceId, $userId);
        $planId = self::planId($settings, $options, $optionTypes);
        $view = $this->manager->details($ref);
        if ($view !== null && $view->planId !== null && $view->planId === $planId) {
            return new Outcome('Already on the plan ' . $planId . ' on Clouduxe: nothing to change.', '');
        }
        return $this->manager->changePlan($ref, $planId, $this->ownServices($serviceId, $userId));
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
     * @param int|null $ageSeconds how long ago Paymenter created the service, when known
     * @return list<array<string, string>>
     */
    public function actions(int $serviceId, int $userId, array $settings, ?int $ageSeconds = null): array
    {
        $ref = $this->ref($serviceId, $userId);
        try {
            $view = $this->manager->details($ref);
        } catch (\Throwable $e) {
            $this->log('details', $serviceId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
            return [self::text('Status', 'Details are not available right now. Please try again later.')];
        }
        if ($view === null) {
            // Nothing on Clouduxe: a set-up that failed would otherwise say "being set up" for ever.
            if ($ageSeconds !== null && $ageSeconds > self::DELAYED_AFTER_SECONDS) {
                return [self::text('Status', 'Set-up of your server is delayed. Please contact support.')];
            }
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

    /** @param array<string, string> $optionTypes */
    public static function planId(array $settings, array $options = [], array $optionTypes = []): string
    {
        $chosen = self::chosen($options, $optionTypes, self::PLAN_OPTION_NAMES, 'plan');
        return OptionChoice::pick($chosen, (string) ($settings['plan'] ?? ''), (string) ($settings['allowed_plans'] ?? ''), 'plan');
    }

    /** @param array<string, string> $optionTypes */
    public static function imageId(array $settings, array $options = [], array $optionTypes = []): ?string
    {
        $chosen = self::chosen($options, $optionTypes, self::IMAGE_OPTION_NAMES, 'operating system');
        $id = OptionChoice::pick($chosen, (string) ($settings['image'] ?? ''), (string) ($settings['allowed_images'] ?? ''), 'operating system');
        return $id === '' ? null : $id;
    }

    /**
     * The user's other services in this Paymenter that use the extension, as the core checks a proxy origin against:
     * active ones for a new order, active and suspended ones for a proxy that already exists.
     *
     * @return list<PanelRef>
     */
    public function ownServices(int $serviceId, int $userId, bool $includeSuspended = true): array
    {
        $out = [];
        foreach ($this->panel->clientServiceIds($userId, $serviceId, $includeSuspended) as $id) {
            $out[] = $this->ref($id, $userId);
        }
        return $out;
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

    /** @param array<string, string> $optionTypes */
    public function spec(int $serviceId, int $userId, array $billing, array $settings, array $options, array $checkout, array $optionTypes = []): OrderSpec
    {
        $cycle = self::cycle($settings, $billing);
        $label = 'Paymenter service ' . $serviceId;
        if (self::isProxy($settings)) {
            // Your customer types the origin in at checkout, so it is checked to be one of this same user's own
            // active Clouduxe servers in this Paymenter before it is ever sent.
            $origin = $this->manager->ownOrigin(
                $this->ownServices($serviceId, $userId, false),
                is_scalar($checkout[self::CHECKOUT_ORIGIN_IP] ?? null) ? (string) $checkout[self::CHECKOUT_ORIGIN_IP] : '',
                is_scalar($checkout[self::CHECKOUT_ORIGIN_PORT] ?? null) ? (string) $checkout[self::CHECKOUT_ORIGIN_PORT] : '',
            );
            return new OrderSpec(
                planId: self::planId($settings, $options, $optionTypes),
                billingCycleMonths: $cycle,
                label: $label,
                profile: trim((string) $settings['proxy_profile']),
                ports: OrderSpec::parsePorts((string) ($settings['proxy_ports'] ?? '')),
                origin: $origin,
            );
        }
        $entered = is_scalar($checkout[self::CHECKOUT_HOSTNAME] ?? null) ? trim((string) $checkout[self::CHECKOUT_HOSTNAME]) : '';
        return new OrderSpec(
            planId: self::planId($settings, $options, $optionTypes),
            billingCycleMonths: $cycle,
            hostname: Hostname::choose($entered, (string) $serviceId, (string) ($settings['hostname_domain'] ?? '')),
            imageId: self::imageId($settings, $options, $optionTypes),
            label: $label,
        );
    }

    /** Logs the facts of a call, never Paymenter's settings or properties (they hold customer input). */
    public function log(string $action, int $serviceId, string $response, bool $success): void
    {
        $this->panel->log($action, (array) Redactor::scrub(['service_id' => $serviceId]), Redactor::maskTokens($response), $success);
    }

    /**
     * The value a plan or image option chose, or null. A value from an option of any type but select or radio is
     * refused: it is whatever your customer typed.
     *
     * @param array<string, string> $types
     */
    private static function chosen(array $options, array $types, array $names, string $what): ?string
    {
        foreach ($options as $k => $v) {
            if (!is_string($k) || !in_array(strtolower(trim($k)), $names, true)) {
                continue;
            }
            $v = is_scalar($v) ? trim((string) $v) : '';
            if ($v === '') {
                return null;
            }
            if (!in_array($types[$k] ?? null, self::SELECT_TYPES, true)) {
                OptionChoice::refuseFreeText($k, $what);
            }
            return $v;
        }
        return null;
    }

    /** @return array{type: string, label: string, text: string} */
    private static function text(string $label, string $text): array
    {
        return ['type' => 'text', 'label' => $label, 'text' => $text];
    }
}
