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

    public function clientServiceIds(int $clientId, int $excludeServiceId): array
    {
        return array_values(array_filter($this->clientServices[$clientId] ?? [], static fn (int $id): bool => $id !== $excludeServiceId));
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'data' => $data, 'response' => $response, 'success' => $success];
    }
}
