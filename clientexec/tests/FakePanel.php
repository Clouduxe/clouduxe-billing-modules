<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec\Tests;

use Clouduxe\BillingModules\Clientexec\Panel;

final class FakePanel implements Panel
{
    /** @var array<int, list<int>> customer id => that customer's active packages the plugin set up */
    public array $activePackages = [];

    /** @var array<int, list<int>> customer id => that customer's other (suspended, cancelled) packages the plugin set up */
    public array $otherPackages = [];

    /** @var list<array{customer: int, exclude: int, activeOnly: bool}> every call, so tests see who asked */
    public array $packageQueries = [];

    public ?string $address = null;

    /** @var list<string> */
    public array $recorded = [];

    /** @var list<array{action: string, package: int, message: string, success: bool}> */
    public array $logs = [];

    public function customerPackageIds(int $customerId, int $excludePackageId, bool $activeOnly): array
    {
        $this->packageQueries[] = ['customer' => $customerId, 'exclude' => $excludePackageId, 'activeOnly' => $activeOnly];
        $ids = array_merge($this->activePackages[$customerId] ?? [], $activeOnly ? [] : ($this->otherPackages[$customerId] ?? []));
        return array_values(array_filter($ids, static fn (int $id): bool => $id !== $excludePackageId));
    }

    public function panelAddress(): ?string
    {
        return $this->address;
    }

    public function recordPanelAddress(string $address): void
    {
        $this->address = $address;
        $this->recorded[] = $address;
    }

    public function log(string $action, int $packageId, string $message, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'package' => $packageId, 'message' => $message, 'success' => $success];
    }
}
