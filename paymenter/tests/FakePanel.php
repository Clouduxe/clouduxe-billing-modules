<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter\Tests;

use Clouduxe\BillingModules\Paymenter\Panel;

final class FakePanel implements Panel
{
    /** @var array<int, list<int>> user id => that user's active services using the extension */
    public array $clientServices = [];

    /** @var list<array{action: string, data: array, response: string, success: bool}> */
    public array $logs = [];

    /** @var array<int, list<int>> user id => that user's suspended services using the extension */
    public array $suspendedServices = [];

    /** @var list<array{user: int, exclude: int, suspended: bool}> every call, so tests see who asked */
    public array $serviceQueries = [];

    public function clientServiceIds(int $userId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        $this->serviceQueries[] = ['user' => $userId, 'exclude' => $excludeServiceId, 'suspended' => $includeSuspended];
        $ids = array_merge($this->clientServices[$userId] ?? [], $includeSuspended ? ($this->suspendedServices[$userId] ?? []) : []);
        return array_values(array_filter($ids, static fn (int $id): bool => $id !== $excludeServiceId));
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'data' => $data, 'response' => $response, 'success' => $success];
    }
}
