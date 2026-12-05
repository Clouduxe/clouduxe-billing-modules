<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec;

/**
 * Panel over the running Clientexec: the plugin's storage, Clientexec's UserPackage model to check who a package
 * belongs to now, and CE_Lib::log for the log.
 */
final class ClientexecRuntime implements Panel
{
    public function __construct(private readonly ClientexecStorage $storage)
    {
    }

    public function customerPackageIds(int $customerId, int $excludePackageId, bool $activeOnly): array
    {
        if ($customerId < 1) {
            return [];
        }
        $out = [];
        foreach ($this->storage->linkedPackageIds($customerId, $excludePackageId) as $id) {
            try {
                $package = new \UserPackage($id);
                // A link row says whom the package was saved for; Clientexec says whom it belongs to now.
                if ((int) $package->getCustomerId() !== $customerId) {
                    continue;
                }
                if ($activeOnly && !$package->isActive()) {
                    continue;
                }
            } catch (\Throwable) {
                // A package Clientexec no longer has is nobody's own server.
                continue;
            }
            $out[] = $id;
        }
        return $out;
    }

    public function panelAddress(): ?string
    {
        return $this->storage->panelAddress();
    }

    public function recordPanelAddress(string $address): void
    {
        $this->storage->recordPanelAddress($address);
    }

    public function log(string $action, int $packageId, string $message, bool $success): void
    {
        try {
            \CE_Lib::log($success ? 4 : 1, 'plugin_clouduxe::' . $action . ' package ' . $packageId . ': ' . $message);
        } catch (\Throwable) {
            // A log write that fails must not turn a finished action into an error.
        }
    }
}
