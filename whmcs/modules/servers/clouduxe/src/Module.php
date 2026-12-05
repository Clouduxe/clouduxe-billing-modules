<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\UsageView;

/**
 * The WHMCS side of the module: turns WHMCS's hook parameters into core calls, and core answers into what WHMCS
 * expects back ("success" or an error string, arrays for the client area and admin tab).
 *
 * Product settings (configoption1..7, in the order clouduxe_ConfigOptions declares them):
 *  1 Plan                 the Clouduxe plan id; it carries the region (vps-nvme-4-mumbai)
 *  2 Operating system     the image id for new servers (ubuntu-24.04)
 *  3 Billing cycle        "match" (the WHMCS service's own cycle) or 1, 3, 6, 12, 24, 36 months
 *  4 Hostname domain      used when the customer's hostname is not a full name: srv<service id>.<domain>
 *  5 Proxy profile        set for a DDoS-protected proxy product (it marks the product as a proxy)
 *  6 Proxy ports          tcp:25565, udp:27015-27030
 *  7 Customer rebuild     lets customers reinstall and reset the password from the client area
 *
 * Your customers' choices override settings 1 and 2 through configurable options named "Plan" and "Operating System".
 * A proxy's origin comes from custom fields named "Origin IP" and "Origin Port".
 */
final class Module
{
    public const PANEL = 'whmcs';

    public const OPT_PLAN = 'configoption1';
    public const OPT_IMAGE = 'configoption2';
    public const OPT_CYCLE = 'configoption3';
    public const OPT_DOMAIN = 'configoption4';
    public const OPT_PROFILE = 'configoption5';
    public const OPT_PORTS = 'configoption6';
    public const OPT_CUSTOMER_REBUILD = 'configoption7';

    private const PLAN_OPTION_NAMES = ['plan', 'clouduxe plan'];
    private const IMAGE_OPTION_NAMES = ['operating system', 'os', 'image'];

    public function __construct(
        private readonly ServiceManager $manager,
        private readonly Panel $panel,
        private readonly string $installId,
        #[\SensitiveParameter] private readonly string $token = '',
    ) {
    }

    /** The module for one hook call, from the WHMCS server's settings: the API token is the server's Password field. */
    public static function boot(array $params): self
    {
        $token = (string) ($params['serverpassword'] ?? '');
        $gateway = SdkGateway::connect($token);
        return new self(new ServiceManager($gateway, new WhmcsStorage()), new WhmcsRuntime(), WhmcsStorage::installId(), $token);
    }

    /**
     * Runs one hook: boots the module and calls $fn; a failure to boot (no token, a bad token) becomes the admin
     * message, or the generic one for a customer.
     *
     * @param \Closure(self): mixed $fn
     */
    public static function hook(array $params, \Closure $fn, bool $customer = false, mixed $onBootFailure = null): mixed
    {
        try {
            $module = self::boot($params);
        } catch (ModuleException $e) {
            return $onBootFailure ?? ($customer ? $e->customerMessage : $e->getMessage());
        } catch (\Throwable $e) {
            return $onBootFailure ?? ($customer ? ErrorCatalog::CUSTOMER_GENERIC : 'Clouduxe: the module could not start (' . get_class($e) . '). Check that the module files are complete.');
        }
        return $fn($module);
    }

    public function ref(array $params): PanelRef
    {
        return new PanelRef(self::PANEL, $this->installId, (int) ($params['serviceid'] ?? 0), isset($params['userid']) ? (int) $params['userid'] : null);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Provisioning hooks: each answers "success" or the admin message.

    public function create(array $params): string
    {
        return $this->run('CreateAccount', $params, fn (): Outcome => $this->manager->create($this->ref($params), $this->spec($params)));
    }

    public function suspend(array $params): string
    {
        return $this->run('SuspendAccount', $params, fn (): Outcome => $this->manager->suspend($this->ref($params)));
    }

    public function unsuspend(array $params): string
    {
        return $this->run('UnsuspendAccount', $params, fn (): Outcome => $this->manager->unsuspend($this->ref($params)));
    }

    public function terminate(array $params): string
    {
        return $this->run('TerminateAccount', $params, fn (): Outcome => $this->manager->terminate($this->ref($params)));
    }

    public function changePackage(array $params): string
    {
        return $this->run('ChangePackage', $params, fn (): Outcome => $this->manager->changePlan($this->ref($params), self::planId($params)));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Custom buttons

    /** An admin button: boot, restart, shutdown, poweroff, reinstall (same OS), resetPassword or refresh. */
    public function adminAction(array $params, string $name): string
    {
        $ref = $this->ref($params);
        return $this->run('admin:' . $name, $params, function () use ($ref, $name, $params): Outcome {
            switch ($name) {
                case 'reinstall':
                    $view = $this->manager->details($ref);
                    $image = $view?->imageId;
                    if ($image === null) {
                        throw ModuleException::refused('The current operating system is not known, so it cannot be reinstalled from here.', ErrorCatalog::CUSTOMER_GENERIC);
                    }
                    return $this->manager->reinstall($ref, $image, $view->hostname);
                case 'resetPassword':
                    return $this->manager->resetPassword($ref);
                case 'refresh':
                    return $this->refresh($params);
                default:
                    return $this->manager->power($ref, $name);
            }
        });
    }

    /**
     * A customer's action from the client area. Answers "success" or a message safe to show your customer.
     * Reinstall and password reset run only when the product allows them (setting 7).
     */
    public function clientAction(array $params, string $name, string $imageId = ''): string
    {
        $ref = $this->ref($params);
        return $this->run('client:' . $name, $params, function () use ($ref, $name, $params, $imageId): Outcome {
            if (in_array($name, ['reinstall', 'resetPassword'], true) && !self::customerRebuild($params)) {
                throw ModuleException::refused('Customer reinstall and password reset are off for this product.', 'This action is not available for your service. Please contact support.');
            }
            return match ($name) {
                'reinstall' => $this->manager->reinstall($ref, $imageId, null, true),
                'resetPassword' => $this->manager->resetPassword($ref, true),
                default => $this->manager->power($ref, $name, true),
            };
        }, true);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Pages

    /** The client area's product details: the template and its variables. */
    public function clientArea(array $params): array
    {
        $ref = $this->ref($params);
        try {
            $view = $this->manager->details($ref);
            if ($view === null) {
                return ['templatefile' => 'templates/clientarea', 'vars' => ['cx' => ['ready' => false, 'statusLabel' => 'Not set up yet', 'fields' => []]]];
            }
            $this->panel->syncAddresses((int) $params['serviceid'], $view);
            $canAct = $view->isActive() && !$view->panelSuspended && $view->hasServer;
            $vars = [
                'ready' => true,
                'statusLabel' => $view->statusLabel(),
                'fields' => $view->customerFields(),
                'canPower' => $canAct,
                'canRebuild' => $canAct && self::customerRebuild($params),
                'images' => [],
                'usage' => null,
            ];
            // The extras are best effort: a failed read leaves them out and keeps the page.
            try {
                if ($vars['canRebuild']) {
                    $vars['images'] = $this->manager->images($ref);
                }
                if ($view->hasServer && $view->isActive()) {
                    $usage = $this->manager->usage($ref);
                    if ($usage !== null) {
                        $vars['usage'] = [
                            'used' => UsageView::human($usage->totalBytes()),
                            'allowance' => $usage->allowanceBytes === null ? 'Unmetered' : UsageView::human($usage->allowanceBytes),
                            'periodEnd' => $usage->periodEnd,
                        ];
                    }
                }
            } catch (ModuleException $e) {
                $this->log('ClientArea', $params, $e->getMessage());
            }
            return ['templatefile' => 'templates/clientarea', 'vars' => ['cx' => $vars]];
        } catch (ModuleException $e) {
            $this->log('ClientArea', $params, $e->getMessage());
            return ['templatefile' => 'templates/error', 'vars' => ['cx' => ['message' => $e->customerMessage]]];
        } catch (\Throwable $e) {
            $this->log('ClientArea', $params, 'Unexpected ' . get_class($e));
            return ['templatefile' => 'templates/error', 'vars' => ['cx' => ['message' => ErrorCatalog::CUSTOMER_GENERIC]]];
        }
    }

    /** @return array<string, string> label => HTML-escaped value, for the admin service page */
    public function adminTabFields(array $params): array
    {
        try {
            $view = $this->manager->details($this->ref($params));
            if ($view === null) {
                return ['Clouduxe' => 'Not ordered yet. Use Create to order the server.'];
            }
            $this->panel->syncAddresses((int) $params['serviceid'], $view);
            $out = [];
            foreach ($view->adminFields() as $label => $value) {
                $out[$label] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            }
            return $out;
        } catch (ModuleException $e) {
            $this->log('AdminServicesTabFields', $params, $e->getMessage());
            return ['Clouduxe' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')];
        } catch (\Throwable $e) {
            $this->log('AdminServicesTabFields', $params, 'Unexpected ' . get_class($e));
            return ['Clouduxe' => 'The service details could not be read. See the module log.'];
        }
    }

    /** Daily, per WHMCS server: copies each service's addresses and traffic into WHMCS. */
    public function usageUpdate(array $params): void
    {
        $serverId = (int) ($params['serverid'] ?? 0);
        $failures = 0;
        foreach ($this->panel->servicesOnServer($serverId) as $row) {
            $ref = new PanelRef(self::PANEL, $this->installId, $row['id'], $row['userid']);
            try {
                $view = $this->manager->details($ref);
                if ($view === null) {
                    continue;
                }
                $this->panel->syncAddresses($row['id'], $view);
                $usage = $this->manager->usage($ref);
                if ($usage !== null) {
                    $this->panel->syncUsage($row['id'], $usage);
                }
            } catch (\Throwable $e) {
                $failures++;
                $this->log('UsageUpdate', ['serviceid' => $row['id']], $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e));
            }
        }
        if ($failures > 0) {
            $this->log('UsageUpdate', ['serverid' => $serverId], $failures . ' service(s) could not be read; see the entries above.');
        }
    }

    /** @return array{success: bool, error: string} */
    public function testConnection(): array
    {
        try {
            $this->manager->testConnection();
            return ['success' => true, 'error' => ''];
        } catch (ModuleException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /** @return array<string, string> plan id => label, for the Plan setting's dropdown */
    public function planLoader(): array
    {
        return $this->manager->planChoices();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Mapping WHMCS parameters

    public static function planId(array $params): string
    {
        $chosen = self::configurable($params, self::PLAN_OPTION_NAMES);
        return $chosen ?? trim((string) ($params[self::OPT_PLAN] ?? ''));
    }

    public static function imageId(array $params): ?string
    {
        $chosen = self::configurable($params, self::IMAGE_OPTION_NAMES);
        $id = $chosen ?? trim((string) ($params[self::OPT_IMAGE] ?? ''));
        return $id === '' ? null : $id;
    }

    public static function isProxy(array $params): bool
    {
        return trim((string) ($params[self::OPT_PROFILE] ?? '')) !== '';
    }

    public static function customerRebuild(array $params): bool
    {
        return in_array(strtolower(trim((string) ($params[self::OPT_CUSTOMER_REBUILD] ?? ''))), ['on', 'yes', '1', 'true'], true);
    }

    public function spec(array $params): OrderSpec
    {
        $serviceId = (string) (int) ($params['serviceid'] ?? 0);
        $cycle = BillingCycle::resolve((string) ($params[self::OPT_CYCLE] ?? 'match'), $this->panel->billingCycle((int) $serviceId));
        $label = 'WHMCS service ' . $serviceId;
        if (self::isProxy($params)) {
            // The origin comes from custom fields the customer fills in, so it is checked to be one of this same
            // client's own active Clouduxe servers in this WHMCS before it is ever sent.
            $custom = is_array($params['customfields'] ?? null) ? $params['customfields'] : [];
            $clientId = (int) ($params['userid'] ?? 0);
            $own = [];
            foreach ($this->panel->clientServiceIds($clientId, (int) $serviceId) as $id) {
                $own[] = new PanelRef(self::PANEL, $this->installId, $id, $clientId);
            }
            $origin = $this->manager->ownOrigin(
                $own,
                (string) self::field($custom, ['origin ip', 'origin']),
                (string) self::field($custom, ['origin port']),
            );
            return new OrderSpec(
                planId: self::planId($params),
                billingCycleMonths: $cycle,
                label: $label,
                profile: trim((string) $params[self::OPT_PROFILE]),
                ports: OrderSpec::parsePorts((string) ($params[self::OPT_PORTS] ?? '')),
                origin: $origin,
            );
        }
        $custom = is_array($params['customfields'] ?? null) ? $params['customfields'] : [];
        $entered = trim((string) ($params['domain'] ?? ''));
        if ($entered === '') {
            $entered = trim((string) self::field($custom, ['hostname']));
        }
        return new OrderSpec(
            planId: self::planId($params),
            billingCycleMonths: $cycle,
            hostname: Hostname::choose($entered, $serviceId, (string) ($params[self::OPT_DOMAIN] ?? '')),
            imageId: self::imageId($params),
            label: $label,
        );
    }

    /** A configurable option's value by name, without case; WHMCS passes the part before "|" of "value|Display name". */
    private static function configurable(array $params, array $names): ?string
    {
        $options = is_array($params['configoptions'] ?? null) ? $params['configoptions'] : [];
        $v = self::field($options, $names);
        $v = is_scalar($v) ? trim((string) $v) : '';
        return $v === '' ? null : $v;
    }

    private static function field(array $fields, array $names): mixed
    {
        foreach ($fields as $k => $v) {
            if (is_string($k) && in_array(strtolower(trim($k)), $names, true)) {
                return $v;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Internals

    private function refresh(array $params): Outcome
    {
        $view = $this->manager->details($this->ref($params));
        if ($view === null) {
            return new Outcome('Not ordered yet.', '');
        }
        $this->panel->syncAddresses((int) $params['serviceid'], $view);
        return new Outcome('Details refreshed: ' . $view->statusLabel() . ($view->primaryIpv4() !== null ? ', ' . $view->primaryIpv4() : '') . '.', '');
    }

    /** @param \Closure(): Outcome $fn */
    private function run(string $action, array $params, \Closure $fn, bool $customer = false): string
    {
        try {
            $outcome = $fn();
            $this->log($action, $params, 'OK: ' . $outcome->adminMessage);
            return 'success';
        } catch (ModuleException $e) {
            $this->log($action, $params, $e->getMessage());
            return $customer ? $e->customerMessage : $e->getMessage();
        } catch (\Throwable $e) {
            $this->log($action, $params, 'Unexpected ' . get_class($e));
            return $customer ? ErrorCatalog::CUSTOMER_GENERIC : 'Clouduxe: an unexpected error (' . get_class($e) . '). See the module log.';
        }
    }

    /** Logs the facts of a call, never WHMCS's whole parameter array (it holds the token and the customer's details). */
    private function log(string $action, array $params, string $response): void
    {
        $request = Redactor::scrub([
            'serviceid' => $params['serviceid'] ?? null,
            'serverid' => $params['serverid'] ?? null,
            'pid' => $params['pid'] ?? null,
            'plan' => isset($params['serviceid']) ? self::planId($params) : null,
        ]);
        $this->panel->log($action, $request, Redactor::maskTokens($response), [$this->token]);
    }
}
