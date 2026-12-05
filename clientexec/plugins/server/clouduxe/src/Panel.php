<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec;

/** What the plugin needs from Clientexec itself, kept behind an interface so the plugin logic is tested without it. */
interface Panel
{
    /**
     * The ids of the customer's other packages that this plugin set up, each checked against Clientexec to still
     * belong to that customer. With $activeOnly, only packages Clientexec shows as active.
     *
     * @return list<int>
     */
    public function customerPackageIds(int $customerId, int $excludePackageId, bool $activeOnly): array;

    /** The address the plugin recorded at its first change on Clouduxe, or null. */
    public function panelAddress(): ?string;

    public function recordPanelAddress(string $address): void;

    /** Writes one line to Clientexec's log. $message is already scrubbed of secrets. */
    public function log(string $action, int $packageId, string $message, bool $success): void;
}
