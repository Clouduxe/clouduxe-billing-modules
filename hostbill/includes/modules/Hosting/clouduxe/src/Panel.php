<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill;

/** What the module needs from HostBill itself, kept behind an interface so the module logic is tested without it. */
interface Panel
{
    /** The address the module recorded at its first change on Clouduxe, or null. */
    public function panelAddress(): ?string;

    public function recordPanelAddress(string $address): void;

    /** Writes one line to the log. $message is already scrubbed of secrets. */
    public function log(string $action, int $accountId, string $message, bool $success): void;
}
