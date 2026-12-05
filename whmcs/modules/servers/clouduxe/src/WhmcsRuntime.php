<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs;

use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\UsageView;

/** The Panel inside a running WHMCS. */
final class WhmcsRuntime implements Panel
{
    public function billingCycle(int $serviceId): ?string
    {
        return WhmcsStorage::billingCycle($serviceId);
    }

    public function syncAddresses(int $serviceId, ServiceView $view): void
    {
        WhmcsStorage::syncAddresses($serviceId, $view);
    }

    public function syncUsage(int $serviceId, UsageView $usage): void
    {
        WhmcsStorage::syncUsage($serviceId, $usage);
    }

    public function servicesOnServer(int $serverId): array
    {
        return WhmcsStorage::servicesOnServer($serverId);
    }

    public function clientServiceIds(int $clientId, int $excludeServiceId): array
    {
        return WhmcsStorage::clientServiceIds($clientId, $excludeServiceId);
    }

    public function log(string $action, array $request, string $response, array $secrets): void
    {
        if (function_exists('logModuleCall')) {
            // The sixth argument lists strings WHMCS scrubs from the entry (developers.whmcs.com/provisioning-modules/module-logging).
            \logModuleCall('clouduxe', $action, $request, $response, '', array_values(array_filter($secrets, static fn (string $s): bool => $s !== '')));
        }
    }
}
