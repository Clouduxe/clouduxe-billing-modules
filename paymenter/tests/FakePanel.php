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

    public function clientServiceIds(int $userId, int $excludeServiceId): array
    {
        return array_values(array_filter($this->clientServices[$userId] ?? [], static fn (int $id): bool => $id !== $excludeServiceId));
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'data' => $data, 'response' => $response, 'success' => $success];
    }
}
