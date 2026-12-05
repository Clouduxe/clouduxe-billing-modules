<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\UsageView;
use Clouduxe\BillingModules\Whmcs\Panel;

final class FakePanel implements Panel
{
    /** @var array<int, string> */
    public array $cycles = [];

    /** @var array<int, ServiceView> */
    public array $addresses = [];

    /** @var array<int, UsageView> */
    public array $usage = [];

    /** @var list<array{id: int, userid: int}> */
    public array $onServer = [];

    /** @var list<array{action: string, request: array, response: string, secrets: list<string>}> */
    public array $logs = [];

    public function billingCycle(int $serviceId): ?string
    {
        return $this->cycles[$serviceId] ?? 'Monthly';
    }

    public function syncAddresses(int $serviceId, ServiceView $view): void
    {
        $this->addresses[$serviceId] = $view;
    }

    public function syncUsage(int $serviceId, UsageView $usage): void
    {
        $this->usage[$serviceId] = $usage;
    }

    public function servicesOnServer(int $serverId): array
    {
        return $this->onServer;
    }

    /** @var array<int, list<int>> client id => that client's services using the module */
    public array $clientServices = [];

    public function clientServiceIds(int $clientId, int $excludeServiceId): array
    {
        return array_values(array_filter($this->clientServices[$clientId] ?? [], static fn (int $id): bool => $id !== $excludeServiceId));
    }

    public function log(string $action, array $request, string $response, array $secrets): void
    {
        $this->logs[] = ['action' => $action, 'request' => $request, 'response' => $response, 'secrets' => $secrets];
    }
}
