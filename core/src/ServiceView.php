<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * A service as a panel shows it. customerFields() is what your customer may see (status, addresses, hostname, OS,
 * region); adminFields() adds the Clouduxe ids and billing dates of your own Clouduxe account. Neither ever holds a
 * password, a price or a token.
 */
final class ServiceView
{
    public const STATUS_LABELS = [
        'pending' => 'Being set up',
        'provisioning' => 'Being set up',
        'active' => 'Active',
        'suspended' => 'Suspended',
        'failed' => 'Set-up failed',
        'terminating' => 'Being terminated',
        'terminated' => 'Terminated',
        'held' => 'Waiting for review',
        'ordered' => 'Being set up',
    ];

    public const POWER_LABELS = [
        'running' => 'Running',
        'stopped' => 'Stopped',
        'building' => 'Building',
        'suspended' => 'Suspended',
        'missing' => 'Unavailable',
        'unknown' => 'Unknown',
    ];

    /**
     * @param list<string> $ipv4
     * @param list<string> $ipv6
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $serviceId = null,
        public readonly ?string $orderId = null,
        public readonly ?string $type = null,
        public readonly ?string $planId = null,
        public readonly ?string $planName = null,
        public readonly ?string $region = null,
        public readonly ?string $powerState = null,
        public readonly ?string $hostname = null,
        public readonly array $ipv4 = [],
        public readonly array $ipv6 = [],
        public readonly ?string $imageName = null,
        public readonly ?string $imageId = null,
        public readonly bool $stale = false,
        public readonly ?string $suspensionReason = null,
        public readonly bool $panelSuspended = false,
        public readonly ?string $paidThrough = null,
        public readonly bool $cancelAtPeriodEnd = false,
        public readonly ?string $deletesAt = null,
        public readonly bool $hasServer = false,
    ) {
    }

    public static function fromService(array $s, LinkState $link): self
    {
        $server = is_array($s['server'] ?? null) ? $s['server'] : null;
        $billing = is_array($s['billing'] ?? null) ? $s['billing'] : null;
        $image = $server !== null && is_array($server['image'] ?? null) ? $server['image'] : null;
        return new self(
            status: self::str($s['status'] ?? null) ?? 'unknown',
            serviceId: self::str($s['id'] ?? null),
            orderId: $link->orderId,
            type: self::str($s['type'] ?? null),
            planId: self::str($s['planId'] ?? null),
            planName: self::str($s['planName'] ?? null),
            region: self::str($s['region'] ?? null),
            powerState: $server !== null ? self::str($server['powerState'] ?? null) : null,
            hostname: $server !== null ? self::str($server['hostname'] ?? null) : null,
            ipv4: $server !== null ? self::strings($server['ipv4'] ?? []) : [],
            ipv6: $server !== null ? self::strings($server['ipv6'] ?? []) : [],
            imageName: $image !== null ? (self::str($image['name'] ?? null) ?? self::str($image['id'] ?? null)) : null,
            imageId: $image !== null ? self::str($image['id'] ?? null) : null,
            stale: $server !== null && ($server['stale'] ?? false) === true,
            suspensionReason: self::str($s['suspensionReason'] ?? null),
            panelSuspended: $link->panelSuspended || (($s['metadata']['panelSuspended'] ?? null) === '1'),
            paidThrough: $billing !== null ? self::str($billing['paidThrough'] ?? null) : null,
            cancelAtPeriodEnd: $billing !== null && ($billing['cancelAtPeriodEnd'] ?? false) === true,
            deletesAt: self::str($s['deletesAt'] ?? null),
            hasServer: $server !== null,
        );
    }

    /** A service whose order is placed but whose Clouduxe service does not exist yet. */
    public static function pending(LinkState $link, string $status = 'ordered'): self
    {
        return new self(status: $status, orderId: $link->orderId, panelSuspended: $link->panelSuspended);
    }

    public function primaryIpv4(): ?string
    {
        return $this->ipv4[0] ?? null;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Marked suspended in the panel while the server may still run: the suspension's power-off failed, has not
     * finished, or could not start because the server was still being built. A panel's action list keeps offering
     * Suspend (a re-run is safe) and the admin's Power off until the server is confirmed stopped.
     */
    public function suspendUnconfirmed(): bool
    {
        return $this->panelSuspended
            && $this->hasServer
            && in_array($this->status, ['active', 'pending', 'provisioning'], true)
            && $this->powerState !== 'stopped';
    }

    /** Whether the admin's Power off can run now for an unconfirmed suspension: only once the server is built. */
    public function canForcePowerOff(): bool
    {
        return $this->suspendUnconfirmed() && $this->status === 'active';
    }

    public function statusLabel(): string
    {
        if ($this->panelSuspended && $this->status === 'active') {
            return 'Suspended';
        }
        return self::STATUS_LABELS[$this->status] ?? 'Unknown';
    }

    public function powerLabel(): ?string
    {
        return $this->powerState === null ? null : (self::POWER_LABELS[$this->powerState] ?? 'Unknown');
    }

    /** @return array<string, string> label => value, for your customer's client area */
    public function customerFields(): array
    {
        $f = ['Status' => $this->statusLabel()];
        if ($this->powerLabel() !== null && $this->status === 'active' && !$this->panelSuspended) {
            $f['Power'] = $this->powerLabel();
        }
        if ($this->hostname !== null) {
            $f['Hostname'] = $this->hostname;
        }
        if ($this->ipv4 !== []) {
            $f['IPv4'] = implode(', ', $this->ipv4);
        }
        if ($this->ipv6 !== []) {
            $f['IPv6'] = implode(', ', $this->ipv6);
        }
        if ($this->imageName !== null) {
            $f['Operating system'] = $this->imageName;
        }
        if ($this->region !== null) {
            $f['Region'] = ucfirst($this->region);
        }
        return $f;
    }

    /** @return array<string, string> label => value, for your admin area */
    public function adminFields(): array
    {
        $f = ['Clouduxe status' => $this->status . ($this->suspensionReason !== null ? ' (' . $this->suspensionReason . ')' : '')];
        if ($this->panelSuspended) {
            $f['Panel suspension'] = match (true) {
                !$this->hasServer => 'Suspended in your panel. A proxy has no power state, so it keeps protecting traffic until it is terminated',
                $this->suspendUnconfirmed() => 'Suspended in your panel, but the server is not confirmed stopped: run Suspend again, or power it off. Your customer\'s power buttons are hidden',
                default => 'Suspended in your panel: powered off, and your customer\'s power buttons are hidden',
            };
        }
        $f['Clouduxe service id'] = $this->serviceId ?? 'not created yet';
        if ($this->orderId !== null) {
            $f['Clouduxe order id'] = $this->orderId;
        }
        if ($this->planId !== null) {
            $f['Clouduxe plan'] = $this->planId . ($this->planName !== null ? ' (' . $this->planName . ')' : '');
        }
        if ($this->paidThrough !== null) {
            $f['Paid on Clouduxe through'] = $this->paidThrough . ($this->cancelAtPeriodEnd ? ' (cancels then)' : '');
        }
        if ($this->deletesAt !== null) {
            $f['Server deleted at'] = $this->deletesAt;
        }
        if ($this->stale) {
            $f['Note'] = 'The server state is more than 5 minutes old.';
        }
        return $f + $this->customerFields();
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** @return list<string> */
    private static function strings(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }
}
