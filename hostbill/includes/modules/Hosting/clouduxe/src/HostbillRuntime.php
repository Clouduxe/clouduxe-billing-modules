<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill;

/**
 * Panel over the running HostBill: the module's storage, and PHP's error log for failures. HostBill's public samples
 * show no module log of their own, so admin-facing outcomes go through addInfo() and addError() in the module class.
 */
final class HostbillRuntime implements Panel
{
    public function __construct(private readonly HostbillStorage $storage)
    {
    }

    public function panelAddress(): ?string
    {
        return $this->storage->panelAddress();
    }

    public function recordPanelAddress(string $address): void
    {
        $this->storage->recordPanelAddress($address);
    }

    public function log(string $action, int $accountId, string $message, bool $success): void
    {
        if ($success) {
            return;
        }
        try {
            error_log('Clouduxe HostBill module: ' . $action . ' account ' . $accountId . ': ' . $message);
        } catch (\Throwable) {
            // A log write that fails must not hide the action's own outcome.
        }
    }
}
