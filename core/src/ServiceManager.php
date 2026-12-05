<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Everything a billing panel module does with a Clouduxe service, panel-neutral. A module turns its hooks into these
 * calls and their Outcome or ModuleException into the panel's own answer.
 *
 *  - create: looks for an order or a service already tied to the panel service before ordering, then orders with a
 *    derived Idempotency-Key, so a retried create never orders twice. It answers once the order is paid (or held for
 *    review): the server is built after that, and details() fills in the address once it exists.
 *  - suspend / unsuspend: the API has no suspension a host can set, so a panel suspension marks the service
 *    (metadata panelSuspended=1), powers the server off, and blocks your customer's power, reinstall and password
 *    actions until unsuspend clears the mark and boots the server.
 *  - terminate, changePlan, power, reinstall, resetPassword, usage, details.
 *
 * Passwords: the module never reads an action's secret. A password reset is always delivered by email by Clouduxe.
 */
final class ServiceManager
{
    /** The scopes the API token needs, and no others. */
    public const REQUIRED_SCOPES = [
        'services:read',
        'services:write',
        'services:lifecycle',
        'services:destructive',
        'orders:read',
        'orders:write',
    ];

    public const POWER_ACTIONS = ['boot', 'shutdown', 'restart', 'poweroff'];

    private const ENDED = ['terminated', 'terminating'];

    private const OPEN_ORDER = ['placed', 'paid', 'held'];

    public function __construct(private readonly Gateway $api, private readonly LinkStore $store)
    {
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ordering

    public function create(PanelRef $ref, OrderSpec $spec): Outcome
    {
        $state = $this->store->load($ref);

        // 1. Already tied to a Clouduxe order or service?
        if ($state->isLinked()) {
            [$service, $order] = $this->resolve($ref, $state);
            if ($service !== null && !in_array($service['status'] ?? null, self::ENDED, true)) {
                return new Outcome(
                    'This service is already tied to Clouduxe service ' . $service['id'] . ' (' . ($service['status'] ?? 'unknown') . '). Nothing was ordered.',
                    'Your server is being set up.',
                    null,
                    (string) $service['id'],
                    $state->orderId,
                );
            }
            if ($service === null && $order !== null) {
                return $this->pendingOutcome($state, $order);
            }
            if ($service !== null) {
                // The tied service has ended: this create orders a new one.
                $state->unlink();
                $this->store->save($ref, $state);
            }
        }

        // 2. Ordered before, but the answer never reached the panel? Find it by reference and adopt it.
        $adopted = $this->adopt($ref, $state);
        if ($adopted !== null) {
            return $adopted;
        }

        // 3. Order.
        $order = ['items' => [$spec->toOrderItem($ref)], 'payment' => ['method' => 'wallet'], 'reference' => $ref->reference(), 'metadata' => $ref->metadata()];
        if ($spec->couponCode !== null && trim($spec->couponCode) !== '') {
            $order['couponCode'] = trim($spec->couponCode);
        }
        $placed = $this->write($ref, $state, 'create', fn (string $key): array => $this->api->createOrder($order, $key), function (array $o, LinkState $s): void {
            $item = self::firstItem($o);
            $s->orderId = self::str($o['id'] ?? null);
            $s->serviceId = self::str($item['serviceId'] ?? null);
            $s->actionId = self::str($item['actionId'] ?? null);
            $s->panelSuspended = false;
        });
        $status = self::str($placed['status'] ?? null) ?? 'placed';
        $admin = 'Ordered on Clouduxe: order ' . ($state->orderId ?? '?') . ' is ' . $status . '.';
        $admin .= $status === 'held' ? ' It is paid and waiting for a review before the server is built.' : ' The server is being built; its address shows here once it is ready.';
        return new Outcome($admin, 'Your server is being set up.', $state->actionId, $state->serviceId, $state->orderId);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Suspension

    public function suspend(PanelRef $ref): Outcome
    {
        [$state, $service] = $this->requireService($ref);
        $id = (string) $service['id'];
        if (!$state->panelSuspended || ($service['metadata']['panelSuspended'] ?? null) !== '1') {
            $this->write($ref, $state, 'suspend-mark', fn (string $key): array => $this->api->updateService($id, ['metadata' => ['panelSuspended' => '1']], $key), function (array $r, LinkState $s): void {
                $s->panelSuspended = true;
            });
        }
        $server = is_array($service['server'] ?? null) ? $service['server'] : null;
        if ($server === null) {
            return new Outcome('Suspended in your panel. This is a proxy, which has no power state: it keeps protecting traffic until it is terminated.', ErrorCatalog::CUSTOMER_SUSPENDED, null, $id);
        }
        if (($service['status'] ?? null) !== 'active') {
            return new Outcome('Suspended in your panel. The Clouduxe service is ' . ($service['status'] ?? 'unknown') . ', so no power action was sent.', ErrorCatalog::CUSTOMER_SUSPENDED, null, $id);
        }
        if (($server['powerState'] ?? null) === 'stopped') {
            return new Outcome('Suspended in your panel. The server was already stopped.', ErrorCatalog::CUSTOMER_SUSPENDED, null, $id);
        }
        try {
            $action = $this->write($ref, $state, 'suspend-power', fn (string $key): array => $this->api->power($id, 'poweroff', $key));
        } catch (ModuleException $e) {
            if ($e->errorCode === 'service_locked') {
                return new Outcome('Suspended in your panel. Clouduxe has already locked the server.', ErrorCatalog::CUSTOMER_SUSPENDED, null, $id);
            }
            throw $e;
        }
        return new Outcome('Suspended: the server is powering off, and your customer\'s power, reinstall and password actions are blocked until you unsuspend it.', ErrorCatalog::CUSTOMER_SUSPENDED, self::str($action['id'] ?? null), $id);
    }

    public function unsuspend(PanelRef $ref): Outcome
    {
        [$state, $service] = $this->requireService($ref);
        $id = (string) $service['id'];
        if ($state->panelSuspended || ($service['metadata']['panelSuspended'] ?? null) === '1') {
            $this->write($ref, $state, 'unsuspend-mark', fn (string $key): array => $this->api->updateService($id, ['metadata' => ['panelSuspended' => null]], $key), function (array $r, LinkState $s): void {
                $s->panelSuspended = false;
            });
        }
        if (($service['status'] ?? null) === 'suspended') {
            throw ModuleException::refused(
                'Unsuspended in your panel, but Clouduxe has suspended this service on your Clouduxe account (' . (self::str($service['suspensionReason'] ?? null) ?? 'other') . '). It stays off until that is resolved: pay any overdue Clouduxe invoice, or contact Clouduxe support.',
                ErrorCatalog::CUSTOMER_SUSPENDED,
                'service_locked',
            );
        }
        $server = is_array($service['server'] ?? null) ? $service['server'] : null;
        if ($server === null || ($service['status'] ?? null) !== 'active' || in_array($server['powerState'] ?? null, ['running', 'building'], true)) {
            return new Outcome('Unsuspended.', 'Your service is active again.', null, $id);
        }
        $action = $this->write($ref, $state, 'unsuspend-power', fn (string $key): array => $this->api->power($id, 'boot', $key));
        return new Outcome('Unsuspended: the server is booting.', 'Your service is active again.', self::str($action['id'] ?? null), $id);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    public function terminate(PanelRef $ref): Outcome
    {
        $state = $this->store->load($ref);
        if (!$state->isLinked()) {
            return new Outcome('Nothing to terminate: this service was never ordered on Clouduxe.', 'Your service has been terminated.');
        }
        [$service, $order] = $this->resolve($ref, $state);
        if ($service === null && $order !== null) {
            throw ModuleException::refused(
                'The Clouduxe order ' . ($state->orderId ?? '') . ' is ' . (self::str($order['status'] ?? null) ?? 'waiting') . ' and its server does not exist yet, so there is nothing to terminate. Run it again once the server exists, or ask Clouduxe support to cancel the order.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'service_not_ready',
            );
        }
        if ($service === null) {
            return new Outcome('Nothing to terminate: the Clouduxe order was cancelled.', 'Your service has been terminated.');
        }
        $id = (string) $service['id'];
        if (in_array($service['status'] ?? null, self::ENDED, true)) {
            $state->advance('create');
            $this->store->save($ref, $state);
            return new Outcome('Already ' . $service['status'] . ' on Clouduxe.', 'Your service has been terminated.', null, $id);
        }
        try {
            $action = $this->write($ref, $state, 'terminate', fn (string $key): array => $this->api->terminate($id, $key), function (array $a, LinkState $s): void {
                // A later create of this panel service is a new order with a new key.
                $s->advance('create');
                $s->panelSuspended = false;
            });
        } catch (ModuleException $e) {
            if ($e->errorCode === 'termination_pending') {
                $state->advance('create');
                $this->store->save($ref, $state);
                return new Outcome('Already being terminated on Clouduxe.', 'Your service has been terminated.', null, $id);
            }
            throw $e;
        }
        return new Outcome('Terminated on Clouduxe: the server and its data are deleted shortly. The current period is not refunded.', 'Your service has been terminated.', self::str($action['id'] ?? null), $id);
    }

    public function changePlan(PanelRef $ref, string $planId): Outcome
    {
        $planId = trim($planId);
        [$state, $service] = $this->requireService($ref);
        $id = (string) $service['id'];
        if ($planId === '') {
            throw ModuleException::refused('No Clouduxe plan is set for the new product.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_plan_missing');
        }
        if (($service['planId'] ?? null) === $planId) {
            return new Outcome('Already on Clouduxe plan ' . $planId . '. Nothing was changed.', 'Your plan has been updated.', null, $id);
        }
        $options = $this->read(fn (): array => $this->api->listPlanOptions($id));
        $allowed = [];
        foreach ($options as $o) {
            if (is_string($o['planId'] ?? null)) {
                $allowed[] = $o['planId'];
            }
        }
        if (!in_array($planId, $allowed, true)) {
            throw ModuleException::refused(
                'Clouduxe plan ' . $planId . ' is not a change this service can make through the API (only upgrades are offered; a move to a smaller plan goes through Clouduxe support). Allowed: ' . ($allowed === [] ? 'none' : implode(', ', $allowed)) . '.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'plan_change_not_allowed',
            );
        }
        $action = $this->write($ref, $state, 'plan-' . $planId, fn (string $key): array => $this->api->changePlan($id, $planId, $key));
        $admin = 'Plan change to ' . $planId . ' started; the charge for the rest of the period is paid from your Clouduxe wallet.';
        if (($service['type'] ?? null) === 'vps') {
            $admin .= ' A VPS gets its new memory and disk at its next power cycle: restart it once the change is applied.';
        }
        return new Outcome($admin, 'Your plan change has started. A restart may be needed to apply it.', self::str($action['id'] ?? null), $id);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Server actions

    public function power(PanelRef $ref, string $action, bool $byCustomer = false): Outcome
    {
        if (!in_array($action, self::POWER_ACTIONS, true)) {
            throw new \InvalidArgumentException('A power action is boot, shutdown, restart or poweroff.');
        }
        [$state, $service] = $this->requireServer($ref, $byCustomer);
        $id = (string) $service['id'];
        $result = $this->write($ref, $state, 'power-' . $action, fn (string $key): array => $this->api->power($id, $action, $key));
        $words = ['boot' => 'Starting', 'shutdown' => 'Shutting down', 'restart' => 'Restarting', 'poweroff' => 'Powering off'][$action];
        return new Outcome($words . ' the server.', $words . ' your server. This can take a minute.', self::str($result['id'] ?? null), $id);
    }

    /**
     * Rebuilds the server with a new OS. The password the build sets is held by Clouduxe and never read by the module:
     * use resetPassword() once the reinstall finishes, and Clouduxe emails the new one.
     */
    public function reinstall(PanelRef $ref, string $imageId, ?string $hostname = null, bool $byCustomer = false): Outcome
    {
        [$state, $service] = $this->requireServer($ref, $byCustomer);
        $id = (string) $service['id'];
        $imageId = trim($imageId);
        $images = $this->images($ref);
        if (!array_key_exists($imageId, $images)) {
            throw ModuleException::refused('That operating system is not offered for this server.', 'That operating system is not available for this server. Please pick another one.', 'image_unavailable');
        }
        $hostname = strtolower(trim((string) $hostname));
        if ($hostname === '') {
            $hostname = (string) ($service['server']['hostname'] ?? '');
        }
        if (!Hostname::isValid($hostname)) {
            throw ModuleException::refused('The hostname is not valid: use a full name such as server1.example.com.', 'The hostname is not valid. Use a name such as server1.example.com.', 'hostname_invalid');
        }
        $action = $this->write($ref, $state, 'reinstall', fn (string $key): array => $this->api->reinstall($id, ['imageId' => $imageId, 'hostname' => $hostname], $key));
        return new Outcome(
            'Reinstall of ' . $images[$imageId] . ' started; everything on the disk is erased. The new root password is never shown in this panel: when the reinstall finishes, run Reset password and Clouduxe emails the new password to your Clouduxe account\'s owner address.',
            'Reinstall started. It takes several minutes and erases everything on the disk. Your new login details are not shown here: our team will send them to you.',
            self::str($action['id'] ?? null),
            $id,
        );
    }

    /** Resets the root (or Administrator) password. Clouduxe emails it to the Clouduxe account's owner address. */
    public function resetPassword(PanelRef $ref, bool $byCustomer = false): Outcome
    {
        [$state, $service] = $this->requireServer($ref, $byCustomer);
        $id = (string) $service['id'];
        $action = $this->write($ref, $state, 'reset-password', fn (string $key): array => $this->api->resetPasswordByEmail($id, $key));
        return new Outcome(
            'Password reset started. Clouduxe emails the new password to your Clouduxe account\'s owner address, not to your customer; it is never shown in this panel.',
            'Password reset requested. Our team will send you the new password.',
            self::str($action['id'] ?? null),
            $id,
        );
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Reads

    /** The service as the panel shows it, or null when it was never ordered. */
    public function details(PanelRef $ref): ?ServiceView
    {
        $state = $this->store->load($ref);
        if (!$state->isLinked()) {
            return null;
        }
        [$service, $order] = $this->resolve($ref, $state);
        if ($service !== null) {
            return ServiceView::fromService($service, $state);
        }
        if ($order !== null) {
            return ServiceView::pending($state, (self::str($order['status'] ?? null) === 'held') ? 'held' : 'ordered');
        }
        return null;
    }

    /** Traffic for the current period, or null when the service has no server yet (or is a proxy). */
    public function usage(PanelRef $ref): ?UsageView
    {
        $state = $this->store->load($ref);
        if (!$state->isLinked()) {
            return null;
        }
        [$service] = $this->resolve($ref, $state);
        if ($service === null || !is_array($service['server'] ?? null) || in_array($service['status'] ?? null, self::ENDED, true)) {
            return null;
        }
        $id = (string) $service['id'];
        return UsageView::fromUsage($this->read(fn (): array => $this->api->getUsage($id)));
    }

    /** @return array<string, string> image id => name, for this server's reinstall */
    public function images(PanelRef $ref): array
    {
        [, $service] = $this->requireService($ref);
        $id = (string) $service['id'];
        $out = [];
        foreach ($this->read(fn (): array => $this->api->listImages($id)) as $img) {
            if (is_string($img['id'] ?? null)) {
                $out[$img['id']] = is_string($img['name'] ?? null) ? $img['name'] : $img['id'];
            }
        }
        return $out;
    }

    /** @return array<string, string> plan id => label, for a product's plan setting */
    public function planChoices(?string $type = null): array
    {
        $out = [];
        foreach ($this->read(fn (): array => $this->api->listPlans($type)) as $p) {
            if (!is_string($p['id'] ?? null)) {
                continue;
            }
            $label = (is_string($p['name'] ?? null) ? $p['name'] : $p['id']);
            if (is_string($p['region'] ?? null)) {
                $label .= ' (' . ucfirst($p['region']) . ')';
            }
            if (($p['available'] ?? true) === false) {
                $label .= ' [sold out]';
            }
            $out[$p['id']] = $label . ' - ' . $p['id'];
        }
        return $out;
    }

    /** @return array<string, string> image id => name, the images a new order for this plan may use */
    public function planImages(string $planId): array
    {
        $plan = $this->read(fn (): array => $this->api->getPlan($planId));
        $out = [];
        foreach (($plan['orderForm']['images'] ?? []) as $img) {
            if (is_array($img) && is_string($img['id'] ?? null)) {
                $out[$img['id']] = is_string($img['name'] ?? null) ? $img['name'] : $img['id'];
            }
        }
        return $out;
    }

    /**
     * The origin for a proxy order, checked to belong to the same panel customer. A customer types the origin in, so
     * it is never trusted: the address must be a current IPv4 address of an active server this module set up for
     * that same customer, read live from Clouduxe (never from a field the panel stores or the customer edits).
     *
     * Clouduxe itself refuses any origin outside your Clouduxe account (origin_invalid), but every server on your
     * account passes that check, including other customers' servers: keeping one customer from protecting, or
     * pointing traffic at, another customer's server is this check's job.
     *
     * @param list<PanelRef> $ownServices the customer's other services in this panel that use this module
     * @return array{ip: string, port: int}
     * @throws ModuleException when the address or port is not valid, or the address is not the customer's own
     */
    public function ownOrigin(array $ownServices, string $ip, string|int|null $port): array
    {
        $ip = trim($ip);
        $port = is_int($port) ? (string) $port : trim((string) $port);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw ModuleException::refused('The proxy origin is not a valid IPv4 address.', self::ORIGIN_CUSTOMER, 'origin_invalid');
        }
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw ModuleException::refused('The proxy origin needs a port from 1 to 65535.', 'Enter the port of your server that the proxy should protect (1 to 65535).', 'origin_invalid');
        }
        foreach ($ownServices as $ref) {
            if (!$ref instanceof PanelRef) {
                continue;
            }
            $state = $this->store->load($ref);
            if ($state->serviceId === null) {
                continue;
            }
            $serviceId = $state->serviceId;
            $service = $this->read(fn (): array => $this->api->getService($serviceId));
            $server = is_array($service['server'] ?? null) ? $service['server'] : null;
            if ($server === null || ($service['status'] ?? null) !== 'active' || !$ref->matches(is_array($service['metadata'] ?? null) ? $service['metadata'] : [])) {
                continue;
            }
            if (in_array($ip, is_array($server['ipv4'] ?? null) ? $server['ipv4'] : [], true)) {
                return ['ip' => $ip, 'port' => (int) $port];
            }
        }
        throw ModuleException::refused(
            'Refused: the proxy origin ' . $ip . ' is not an address of an active server this customer has with you through this module.',
            self::ORIGIN_CUSTOMER,
            'origin_not_yours',
        );
    }

    private const ORIGIN_CUSTOMER = 'The origin must be the IP address of one of your own active servers with us.';

    /**
     * Checks the token: it must answer, and hold every scope in REQUIRED_SCOPES.
     *
     * @throws ModuleException naming what is wrong
     */
    public function testConnection(): Outcome
    {
        $token = $this->read(fn (): array => $this->api->currentToken());
        $scopes = is_array($token['scopes'] ?? null) ? $token['scopes'] : [];
        $missing = array_values(array_diff(self::REQUIRED_SCOPES, $scopes));
        if ($missing !== []) {
            throw ModuleException::configuration('Connected, but the API token is missing these scopes: ' . implode(', ', $missing) . '. Make a token with exactly: ' . implode(', ', self::REQUIRED_SCOPES) . '.');
        }
        $extra = array_values(array_diff($scopes, self::REQUIRED_SCOPES));
        $mode = ($token['livemode'] ?? true) === false ? ' This is a sandbox (test) token: servers and money are simulated.' : '';
        $note = $extra !== [] ? ' The token also holds scopes the module does not need (' . implode(', ', $extra) . '); a token with only the required ones is safer.' : '';
        return new Outcome('Connected to Clouduxe.' . $mode . $note, '');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Internals

    /**
     * The tied service and, while it does not exist yet, its order. Follows an order to its service once it is
     * built, and forgets an order that was cancelled.
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function resolve(PanelRef $ref, LinkState $state): array
    {
        if ($state->serviceId !== null) {
            $id = $state->serviceId;
            return [$this->read(fn (): array => $this->api->getService($id)), null];
        }
        if ($state->orderId === null) {
            return [null, null];
        }
        $orderId = $state->orderId;
        $order = $this->read(fn (): array => $this->api->getOrder($orderId));
        if (($order['status'] ?? null) === 'cancelled') {
            $state->unlink();
            $state->advance('create');
            $this->store->save($ref, $state);
            return [null, null];
        }
        $item = self::firstItem($order);
        $serviceId = self::str($item['serviceId'] ?? null);
        if ($serviceId === null) {
            return [null, $order];
        }
        $state->serviceId = $serviceId;
        $state->actionId = self::str($item['actionId'] ?? null) ?? $state->actionId;
        $this->store->save($ref, $state);
        return [$this->read(fn (): array => $this->api->getService($serviceId)), null];
    }

    /** Ties the panel service to a Clouduxe service or open order found by its reference, if there is one. */
    private function adopt(PanelRef $ref, LinkState $state): ?Outcome
    {
        $reference = $ref->reference();
        foreach ($this->read(fn (): array => $this->api->listServicesByReference($reference)) as $s) {
            if (!is_string($s['id'] ?? null) || in_array($s['status'] ?? null, self::ENDED, true)) {
                continue;
            }
            if (!$ref->matches(is_array($s['metadata'] ?? null) ? $s['metadata'] : [])) {
                continue;
            }
            $state->serviceId = $s['id'];
            $state->orderId = null;
            $state->panelSuspended = ($s['metadata']['panelSuspended'] ?? null) === '1';
            $state->advance('create');
            $this->store->save($ref, $state);
            return new Outcome('Found Clouduxe service ' . $s['id'] . ' already ordered for this service and tied it. Nothing new was ordered.', 'Your server is being set up.', null, $s['id']);
        }
        foreach ($this->read(fn (): array => $this->api->listOrdersByReference($reference)) as $o) {
            if (!is_string($o['id'] ?? null) || !in_array($o['status'] ?? null, self::OPEN_ORDER, true)) {
                continue;
            }
            if (!$ref->matches(is_array($o['metadata'] ?? null) ? $o['metadata'] : [])) {
                continue;
            }
            $item = self::firstItem($o);
            if (self::str($item['serviceId'] ?? null) !== null) {
                // Its service exists and was not found live above: it has ended.
                continue;
            }
            $state->orderId = $o['id'];
            $state->serviceId = null;
            $state->actionId = self::str($item['actionId'] ?? null);
            $state->advance('create');
            $this->store->save($ref, $state);
            return $this->pendingOutcome($state, $o, true);
        }
        return null;
    }

    private function pendingOutcome(LinkState $state, array $order, bool $adopted = false): Outcome
    {
        $status = self::str($order['status'] ?? null) ?? 'placed';
        $admin = ($adopted ? 'Found Clouduxe order ' : 'Clouduxe order ') . ($state->orderId ?? '?') . ' is ' . $status . ($adopted ? ' for this service and tied it. Nothing new was ordered.' : '. Nothing new was ordered.');
        if ($status === 'held') {
            $admin .= ' It is paid and waiting for a review before the server is built.';
        }
        return new Outcome($admin, 'Your server is being set up.', $state->actionId, null, $state->orderId);
    }

    /**
     * The tied service, which must exist.
     *
     * @return array{0: LinkState, 1: array}
     */
    private function requireService(PanelRef $ref): array
    {
        $state = $this->store->load($ref);
        if (!$state->isLinked()) {
            throw ModuleException::refused('This service is not tied to a Clouduxe service yet. Run Create first.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_not_linked');
        }
        [$service] = $this->resolve($ref, $state);
        if ($service === null) {
            if ($state->isLinked()) {
                throw ModuleException::refused('The Clouduxe server does not exist yet: its order is still being processed.', ErrorCatalog::CUSTOMER_BUILDING, 'service_not_ready');
            }
            throw ModuleException::refused('The Clouduxe order for this service was cancelled. Run Create to order again.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_not_linked');
        }
        return [$state, $service];
    }

    /**
     * The tied service, which must be an active server; for your customer, also not suspended in the panel.
     *
     * @return array{0: LinkState, 1: array}
     */
    private function requireServer(PanelRef $ref, bool $byCustomer): array
    {
        [$state, $service] = $this->requireService($ref);
        $panelSuspended = $state->panelSuspended || ($service['metadata']['panelSuspended'] ?? null) === '1';
        if ($byCustomer && $panelSuspended) {
            throw ModuleException::refused('Refused: the service is suspended in your panel.', ErrorCatalog::CUSTOMER_SUSPENDED, 'cx_panel_suspended');
        }
        if (!is_array($service['server'] ?? null)) {
            throw ModuleException::refused('This service has no server (a proxy), so it has no power, reinstall or password actions.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_no_server');
        }
        $status = $service['status'] ?? null;
        if ($status !== 'active') {
            $customer = in_array($status, ['pending', 'provisioning'], true) ? ErrorCatalog::CUSTOMER_BUILDING : ($status === 'suspended' ? ErrorCatalog::CUSTOMER_SUSPENDED : ErrorCatalog::CUSTOMER_GENERIC);
            throw ModuleException::refused('The Clouduxe service is ' . (is_string($status) ? $status : 'unknown') . ', not active, so this action cannot run.', $customer, 'cx_not_active');
        }
        return [$state, $service];
    }

    /**
     * Runs one write with the action's derived Idempotency-Key. On an answer, the action's generation moves on (the
     * next request is a new one), $apply records what the answer changed, and the state is saved. With no answer, the
     * generation stays, so running it again reuses the key and the API never does it twice.
     *
     * @param \Closure(string): array              $call
     * @param (\Closure(array, LinkState): void)|null $apply
     */
    private function write(PanelRef $ref, LinkState $state, string $action, \Closure $call, ?\Closure $apply = null): array
    {
        $key = IdempotencyKey::derive($ref, $action, $state->generation($action));
        try {
            $result = $call($key);
        } catch (ApiFailure $f) {
            if ($f->errorCode === 'idempotency_mismatch') {
                // This key already ran with another request: the next attempt must be a new request.
                $state->advance($action);
                $this->store->save($ref, $state);
            }
            throw ErrorCatalog::fromFailure($f);
        }
        $state->advance($action);
        if ($apply !== null) {
            $apply($result, $state);
        }
        $this->store->save($ref, $state);
        return $result;
    }

    /**
     * @param \Closure(): array $call
     */
    private function read(\Closure $call): array
    {
        try {
            return $call();
        } catch (ApiFailure $f) {
            throw ErrorCatalog::fromFailure($f);
        }
    }

    private static function firstItem(array $order): array
    {
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $first = $items[0] ?? null;
        return is_array($first) ? $first : [];
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
