<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\SshKeys;
use Clouduxe\BillingModules\Core\UsageView;

/**
 * The Clientexec side of the plugin, without Clientexec itself: turns a user package's settings and Clientexec's
 * calls into core calls. PluginClouduxe feeds it and turns its answers and ModuleExceptions into Clientexec's
 * messages, CE_Exceptions and views.
 *
 * Package settings (the package's plugin fields, $args['package']['variables']):
 *  plan              the Clouduxe plan id; it carries the region (vps-nvme-4-mumbai)
 *  image             the image id for new servers (ubuntu-24.04); empty for a proxy
 *  cycle             1, 3, 6, 12, 24 or 36 months
 *  hostname_domain   used when the package's domain is not a full name: srv<package id>.<domain>
 *  proxy_profile     set for a DDoS-protected proxy package (it marks the package as a proxy)
 *  proxy_ports       tcp:25565, udp:27015-27030
 *  customer_rebuild  ticked: customers may reset the root password, and reinstall when SSH keys are set
 *  ssh_key_ids       keys from your Clouduxe key library installed for root on reinstall; reinstall is off without
 *
 * One package is one plan and one image: the plugin reads no addons, because Clientexec's public developer kit does
 * not say what value an addon hands a server plugin, and a plan or image a customer could set is never guessed at.
 */
final class Provisioner
{
    public const PANEL = 'clientexec';

    /** Clientexec action names (the plugin's Actions setting) for power, and the core action each runs. */
    public const POWER = ['Boot' => 'boot', 'Restart' => 'restart', 'Shutdown' => 'shutdown', 'PowerOff' => 'poweroff'];

    /** What a customer may ask for from the Server tab. */
    public const CUSTOMER_ACTIONS = ['boot', 'restart', 'shutdown', 'poweroff', 'reinstall', 'reset_password'];

    public const CONFIRM_HOW = 'run the action ConfirmMoved on any package that uses a Clouduxe server, in the Clientexec admin.';

    public const NOT_YOURS = 'You are trying to access a product that does not exist.';
    public const FORM_EXPIRED = 'This page has expired. Reload it and try again.';

    public function __construct(
        private readonly ServiceManager $manager,
        private readonly Panel $panel,
        private readonly string $installId,
    ) {
    }

    public function ref(int $packageId, int $customerId): PanelRef
    {
        return new PanelRef(self::PANEL, $this->installId, (string) $packageId, $customerId > 0 ? (string) $customerId : null);
    }

    /**
     * The address the plugin compares: Clientexec's URL setting, which a copy of the database carries, and where this
     * copy of the plugin runs (PanelAddress::local: host name, folder, machine id), which it does not. Empty when the
     * URL setting is empty, and then every change pauses.
     */
    public static function address(string $softwareUrl, string $local): string
    {
        $url = PanelAddress::normalize($softwareUrl);
        return $url === '' || trim($local) === '' ? '' : $url . ' on ' . $local;
    }

    /**
     * The check ServiceManager runs before every change on Clouduxe: changes pause while Clientexec runs at another
     * address than the one recorded, so a copy (staging, a restored backup) with the same token never acts on your
     * live customers' servers. An empty address pauses too: the plugin cannot tell this panel from a copy.
     *
     * @param \Closure(): string $currentAddress Clientexec's own address now (see address())
     */
    public static function writeGuard(Panel $panel, \Closure $currentAddress): \Closure
    {
        return static function () use ($panel, $currentAddress): void {
            $current = (string) $currentAddress();
            if (PanelAddress::normalize($current) === '') {
                throw new ModuleException(
                    'Clouduxe: changes are paused because Clientexec gave no address of its own (its Clientexec URL setting is empty, or the machine reports no host name), so the plugin cannot tell this panel from a copy. Set the Clientexec URL in Clientexec\'s settings, or give the machine a host name, then run the action again.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cx_panel_moved',
                );
            }
            PanelAddress::guard($panel->panelAddress(), $current, static function (string $a) use ($panel): void {
                $panel->recordPanelAddress($a);
            }, self::CONFIRM_HOW);
        };
    }

    /** The admin's ConfirmMoved action: records the address Clientexec runs at now, so changes run again. */
    public function confirmMoved(string $currentAddress): Outcome
    {
        $now = PanelAddress::normalize($currentAddress);
        if ($now === '') {
            throw ModuleException::configuration('Clientexec did not give its own address, so nothing was recorded. Set the Clientexec URL in its settings.');
        }
        $was = PanelAddress::normalize($this->panel->panelAddress());
        if ($was === $now) {
            return new Outcome('The plugin already runs at ' . $now . '. Nothing was changed.', '');
        }
        $this->panel->recordPanelAddress($now);
        return new Outcome('Recorded ' . $now . ' as this Clientexec\'s address' . ($was !== '' ? ' (it was ' . $was . ')' : '') . '. Changes on Clouduxe run again.', '');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /**
     * Orders the server for a package Clientexec is activating.
     *
     * @param array<string, mixed> $vars the package's plugin settings
     * @param string               $domain the package's domain name, used as the hostname
     * @param string               $originIp, $originPort for a proxy: what the customer entered in the package's
     *                                       origin custom fields
     */
    public function create(int $packageId, int $customerId, array $vars, string $domain, string $originIp = '', string $originPort = ''): Outcome
    {
        $this->requireIds($packageId, $customerId);
        return $this->manager->create(
            $this->ref($packageId, $customerId),
            fn (): OrderSpec => $this->spec($packageId, $customerId, $vars, $domain, $originIp, $originPort),
        );
    }

    public function suspend(int $packageId, int $customerId): Outcome
    {
        $this->requireIds($packageId, $customerId);
        return $this->manager->suspend($this->ref($packageId, $customerId));
    }

    public function unsuspend(int $packageId, int $customerId): Outcome
    {
        $this->requireIds($packageId, $customerId);
        return $this->manager->unsuspend($this->ref($packageId, $customerId), $this->ownServices($packageId, $customerId, true));
    }

    public function delete(int $packageId, int $customerId): Outcome
    {
        $this->requireIds($packageId, $customerId);
        return $this->manager->terminate($this->ref($packageId, $customerId));
    }

    /**
     * Applies Clientexec's changes ($args['changes']). A package change orders the new package's plan: Clientexec
     * has already moved the package when the plugin hears of it, so a change Clouduxe refuses ends with the message
     * to move the package back. A new password is never sent: root passwords are only ever emailed by Clouduxe.
     * Answers null when nothing in the changes is for Clouduxe.
     *
     * The kit documents only $args['package']['name_on_server'] as carrying the new package on a package change. When
     * Clientexec fills it in and it names another plan than the package's Plan setting, the change is refused: the
     * plugin never guesses which of the two the admin meant. A change that finds the server already on the plan says
     * so plainly, so an upgrade that changed nothing is never mistaken for one that ran.
     *
     * @param array<string, mixed> $vars         the package's plugin settings, already those of the new package
     * @param array<string, mixed> $changes      what changed
     * @param string               $nameOnServer $args['package']['name_on_server']
     */
    public function update(int $packageId, int $customerId, array $vars, array $changes, string $nameOnServer = ''): ?Outcome
    {
        $this->requireIds($packageId, $customerId);
        $outcome = null;
        if (array_key_exists('package', $changes)) {
            $plan = self::planId($vars);
            $named = trim($nameOnServer);
            if ($named !== '' && $named !== $plan) {
                throw ModuleException::refused(
                    'Clouduxe: plan not changed. Clientexec names the new package\'s plan "' . $named . '", but its Plan setting is "' . $plan . '". Make the two agree on the new package (or empty "package name on server"), then run the change again.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cx_plan_mismatch',
                );
            }
            $outcome = $this->manager->changePlan($this->ref($packageId, $customerId), $plan, $this->ownServices($packageId, $customerId, true));
            if ($outcome->actionId === null && str_starts_with($outcome->adminMessage, 'Already on')) {
                $outcome = new Outcome(
                    'Clouduxe: nothing was changed. The server is already on plan ' . $plan . ', the Plan setting of the new package. If this package change should change the server, check the new package\'s Plan setting.',
                    $outcome->customerMessage,
                    null,
                    $outcome->serviceId,
                );
            }
        }
        if (array_key_exists('password', $changes)) {
            // Worded for any reader: it names no supplier, and never repeats the password.
            throw ModuleException::refused(
                ($outcome !== null ? 'The package change in this update was handled, and is not sent again if you run it again. ' : '') . 'The new password was not applied to the server: root passwords are reset by email, with the ResetPassword action.',
                'The new password was not applied to the server. Please ask support for a root password reset.',
                'cx_password_not_sent',
            );
        }
        return $outcome;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Actions

    /** An admin action from the package's action list. */
    public function adminAction(int $packageId, int $customerId, array $vars, string $action): Outcome
    {
        $this->requireIds($packageId, $customerId);
        $ref = $this->ref($packageId, $customerId);
        if (isset(self::POWER[$action])) {
            return $this->manager->power($ref, self::POWER[$action]);
        }
        switch ($action) {
            case 'Reinstall':
                $keys = SshKeys::parse((string) ($vars['ssh_key_ids'] ?? ''));
                $view = $this->manager->details($ref);
                $image = $view?->imageId;
                if ($image === null) {
                    throw ModuleException::refused('The current operating system is not known, so it cannot be reinstalled from here.', ErrorCatalog::CUSTOMER_GENERIC);
                }
                return $this->manager->reinstall($ref, $image, $keys, $view->hostname);
            case 'ResetPassword':
                return $this->manager->resetPassword($ref);
            default:
                throw ModuleException::refused('Unknown action.', ErrorCatalog::CUSTOMER_GENERIC);
        }
    }

    /**
     * Your customer's action from the Server tab. Refused before any call unless the customer viewing is the
     * package's own and the form carries this session's token for this package. Reinstall and password reset run
     * only when the package allows them.
     *
     * @param array<string, mixed> $request the posted form: cx_token, cx_action, and cx_image for a reinstall
     */
    public function customerAction(int $packageId, int $ownerId, int $viewerId, array $vars, array $request, string $session, #[\SensitiveParameter] string $secret): Outcome
    {
        if ($packageId < 1 || $ownerId < 1 || $viewerId !== $ownerId) {
            throw ModuleException::refused('Refused: a customer asked for an action on a package that is not theirs.', self::NOT_YOURS, 'not_yours');
        }
        if (!FormToken::verify($secret, $session, self::scope($packageId), $request[FormToken::FIELD] ?? null)) {
            throw ModuleException::refused('Refused: the form token is missing or wrong (an old page, another session, or a page on another site).', self::FORM_EXPIRED, 'cx_form_token');
        }
        $name = is_string($request['cx_action'] ?? null) ? $request['cx_action'] : '';
        if (!in_array($name, self::CUSTOMER_ACTIONS, true)) {
            throw ModuleException::refused('Unknown action.', 'This action is not available for your service.');
        }
        if (in_array($name, ['reinstall', 'reset_password'], true) && !self::customerRebuild($vars)) {
            throw ModuleException::refused('Customer reinstall and password reset are off for this package.', 'This action is not available for your service. Please contact support.');
        }
        $ref = $this->ref($packageId, $ownerId);
        return match ($name) {
            'reinstall' => $this->manager->reinstall($ref, is_string($request['cx_image'] ?? null) ? trim($request['cx_image']) : '', SshKeys::parse((string) ($vars['ssh_key_ids'] ?? '')), null, true),
            'reset_password' => $this->manager->resetPassword($ref, true),
            default => $this->manager->power($ref, $name, true),
        };
    }

    /** The token the Server tab's form carries, bound to this session and this package. */
    public static function formToken(int $packageId, string $session, #[\SensitiveParameter] string $secret): string
    {
        return FormToken::make($secret, $session, self::scope($packageId));
    }

    /**
     * The actions Clientexec shows for the package now, read from Clouduxe. ConfirmMoved shows only while Clientexec
     * runs at another address than the one recorded.
     *
     * @return list<string>
     */
    public function availableActions(int $packageId, int $customerId, array $vars, string $currentAddress): array
    {
        $this->requireIds($packageId, $customerId);
        $view = $this->manager->details($this->ref($packageId, $customerId));
        if ($view === null) {
            $actions = ['Create'];
        } else {
            $actions = [$view->panelSuspended ? 'UnSuspend' : 'Suspend'];
            if ($view->suspendUnconfirmed()) {
                // Marked suspended, but the server may still run: keep Suspend (a re-run is safe) and Power off.
                $actions[] = 'Suspend';
                if ($view->canForcePowerOff()) {
                    $actions[] = 'PowerOff';
                }
            }
            if ($view->hasServer && $view->isActive() && !$view->panelSuspended) {
                array_push($actions, ...array_keys(self::POWER));
                $actions[] = 'ResetPassword';
                if (SshKeys::isSet((string) ($vars['ssh_key_ids'] ?? ''))) {
                    $actions[] = 'Reinstall';
                }
            }
            $actions[] = 'Delete';
        }
        $was = PanelAddress::normalize($this->panel->panelAddress());
        $now = PanelAddress::normalize($currentAddress);
        if ($was !== '' && $now !== '' && $was !== $now) {
            $actions[] = 'ConfirmMoved';
        }
        return $actions;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Views

    /**
     * What a package page shows. Never throws: a failed read becomes a message. Every value is plain text; the views
     * escape it.
     *
     * @return array{ready: bool, message: ?string, status: string, fields: array<string, string>, canPower: bool,
     *               canReinstall: bool, canResetPassword: bool, images: array<string, string>, usage: ?array<string, ?string>}
     */
    public function view(int $packageId, int $customerId, array $vars, bool $customer, bool $extras = true): array
    {
        $out = ['ready' => false, 'message' => null, 'status' => 'Not set up yet', 'fields' => [], 'canPower' => false, 'canReinstall' => false, 'canResetPassword' => false, 'images' => [], 'usage' => null];
        if ($packageId < 1 || $customerId < 1) {
            $out['message'] = $customer ? ErrorCatalog::CUSTOMER_GENERIC : 'Clouduxe: this package has no id or customer yet.';
            return $out;
        }
        $ref = $this->ref($packageId, $customerId);
        try {
            $view = $this->manager->details($ref);
        } catch (ModuleException $e) {
            $this->log('details', $packageId, $e->getMessage(), false);
            $out['message'] = $customer ? $e->customerMessage : $e->getMessage();
            return $out;
        } catch (\Throwable $e) {
            $this->log('details', $packageId, 'Unexpected ' . get_class($e), false);
            $out['message'] = $customer ? ErrorCatalog::CUSTOMER_GENERIC : 'Clouduxe: the service details could not be read. See the Clientexec log.';
            return $out;
        }
        if ($view === null) {
            $out['message'] = $customer ? 'Your server is being set up.' : 'Not ordered on Clouduxe yet. Activating the package orders it.';
            return $out;
        }
        $canAct = $view->isActive() && !$view->panelSuspended && $view->hasServer;
        $allowed = $customer ? self::customerRebuild($vars) : true;
        $keys = SshKeys::isSet((string) ($vars['ssh_key_ids'] ?? ''));
        $out['ready'] = true;
        $out['status'] = $view->statusLabel();
        // The admin tab shows what your customer sees: any staff member who can open the client's profile sees it, and
        // the Clouduxe ids and your account's billing dates stay in the Clouduxe panel.
        $out['fields'] = $view->customerFields();
        $out['canPower'] = $canAct;
        $out['canResetPassword'] = $canAct && $allowed;
        $out['canReinstall'] = $canAct && $allowed && $keys;
        if (!$customer && !$keys) {
            $out['fields']['Reinstall'] = 'Off: set the SSH key ids on the package to allow it.';
        }
        if (!$extras) {
            return $out;
        }
        // The extras are best effort: a failed read leaves them out and keeps the page.
        try {
            if ($customer && $out['canReinstall']) {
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
            $this->log('details', $packageId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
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
    // Mapping Clientexec data

    public static function planId(array $vars): string
    {
        $plan = trim(is_scalar($vars['plan'] ?? null) ? (string) $vars['plan'] : '');
        return $plan === '0' ? '' : $plan;
    }

    public static function imageId(array $vars): ?string
    {
        $image = trim(is_scalar($vars['image'] ?? null) ? (string) $vars['image'] : '');
        return $image === '' ? null : $image;
    }

    public static function isProxy(array $vars): bool
    {
        return trim(is_scalar($vars['proxy_profile'] ?? null) ? (string) $vars['proxy_profile'] : '') !== '';
    }

    public static function customerRebuild(array $vars): bool
    {
        $v = $vars['customer_rebuild'] ?? '';
        return $v === true || in_array(strtolower(trim(is_scalar($v) ? (string) $v : '')), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * The Clouduxe cycle: the package's fixed setting. Clientexec does not hand a server plugin the package's own
     * billing cycle, so there is no "match the billing cycle" setting.
     */
    public static function cycle(array $vars): int
    {
        $setting = strtolower(trim(is_scalar($vars['cycle'] ?? null) ? (string) $vars['cycle'] : ''));
        if ($setting === '' || $setting === '0' || $setting === 'match') {
            throw ModuleException::refused('Set the Clouduxe billing cycle on the package: 1, 3, 6, 12, 24 or 36 months.', ErrorCatalog::CUSTOMER_GENERIC, 'cycle_unavailable');
        }
        return BillingCycle::resolve($setting, null);
    }

    /** @param array<string, mixed> $vars */
    public function spec(int $packageId, int $customerId, array $vars, string $domain, string $originIp = '', string $originPort = ''): OrderSpec
    {
        $cycle = self::cycle($vars);
        $label = 'Clientexec package ' . $packageId;
        $plan = self::planId($vars);
        if ($plan !== '') {
            // The package is a proxy when its Proxy profile is set; the plan must be of the same kind.
            $type = $this->manager->planType($plan);
            $wanted = self::isProxy($vars) ? ['proxy'] : ['vps', 'dedicated'];
            if (!in_array($type, $wanted, true)) {
                throw ModuleException::refused(
                    'Refused: plan ' . $plan . ' is a ' . ($type ?? 'unknown') . ' plan, but the package is set up as a ' . (self::isProxy($vars) ? 'proxy (its Proxy profile is set)' : 'server (its Proxy profile is empty)') . '. Fix the package\'s Plan or Proxy profile.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cx_plan_type_mismatch',
                );
            }
        }
        if (self::isProxy($vars)) {
            // Your customer types the origin in at signup, so it is checked to be one of this same customer's own
            // active Clouduxe servers in this Clientexec before it is ever sent.
            $origin = $this->manager->ownOrigin($this->ownServices($packageId, $customerId, false), $originIp, $originPort);
            return new OrderSpec(
                planId: self::planId($vars),
                billingCycleMonths: $cycle,
                label: $label,
                profile: trim((string) $vars['proxy_profile']),
                ports: OrderSpec::parsePorts(is_scalar($vars['proxy_ports'] ?? null) ? (string) $vars['proxy_ports'] : ''),
                origin: $origin,
            );
        }
        return new OrderSpec(
            planId: self::planId($vars),
            billingCycleMonths: $cycle,
            hostname: Hostname::choose(trim($domain), (string) $packageId, is_scalar($vars['hostname_domain'] ?? null) ? (string) $vars['hostname_domain'] : ''),
            imageId: self::imageId($vars),
            label: $label,
        );
    }

    /**
     * The customer's other packages this plugin set up, as the core checks a proxy origin against: active ones for a
     * new order; for a proxy that already exists, every package still the customer's (Clouduxe then counts only
     * servers that are active or suspended there).
     *
     * @return list<PanelRef>
     */
    public function ownServices(int $packageId, int $customerId, bool $existing): array
    {
        $out = [];
        foreach ($this->panel->customerPackageIds($customerId, $packageId, !$existing) as $id) {
            $out[] = $this->ref($id, $customerId);
        }
        return $out;
    }

    /** Logs the facts of a call, never Clientexec's whole $args (they hold customer details and the token). */
    public function log(string $action, int $packageId, string $message, bool $success): void
    {
        $this->panel->log($action, $packageId, Redactor::maskTokens($message), $success);
    }

    private static function scope(int $packageId): string
    {
        return 'clientexec:' . $packageId;
    }

    /**
     * Every Clouduxe order and key is tied to the package id, and a proxy's origin to the customer id, so a call
     * without them is refused before anything is read or sent.
     */
    private function requireIds(int $packageId, int $customerId): void
    {
        if ($packageId < 1 || $customerId < 1) {
            throw ModuleException::refused(
                'Clouduxe: this package has no id or no customer yet, so nothing was sent. Save the package to a customer, then run the action again.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'package_id_missing',
            );
        }
    }
}
