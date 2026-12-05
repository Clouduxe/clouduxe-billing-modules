<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta\Tests;

use Clouduxe\BillingModules\Blesta\Panel;

final class FakePanel implements Panel
{
    /** @var array<int, list<int>> client id => that client's active services using the module */
    public array $clientServices = [];

    /** @var list<array{action: string, data: array, response: string, success: bool}> */
    public array $logs = [];

    /** @var array<int, list<int>> client id => that client's suspended services using the module */
    public array $suspendedServices = [];

    /** @var list<array{client: int, exclude: int, suspended: bool}> every call, so tests see who asked */
    public array $serviceQueries = [];

    public function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        $this->serviceQueries[] = ['client' => $clientId, 'exclude' => $excludeServiceId, 'suspended' => $includeSuspended];
        $ids = array_merge($this->clientServices[$clientId] ?? [], $includeSuspended ? ($this->suspendedServices[$clientId] ?? []) : []);
        return array_values(array_filter($ids, static fn (int $id): bool => $id !== $excludeServiceId));
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'data' => $data, 'response' => $response, 'success' => $success];
    }
}
