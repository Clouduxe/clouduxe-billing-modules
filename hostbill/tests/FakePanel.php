<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill\Tests;

use Clouduxe\BillingModules\Hostbill\Panel;

final class FakePanel implements Panel
{
    public ?string $address = null;

    /** @var list<string> */
    public array $recorded = [];

    /** @var list<array{action: string, account: int, message: string, success: bool}> */
    public array $logs = [];

    public function panelAddress(): ?string
    {
        return $this->address;
    }

    public function recordPanelAddress(string $address): void
    {
        $this->address = $address;
        $this->recorded[] = $address;
    }

    public function log(string $action, int $accountId, string $message, bool $success): void
    {
        $this->logs[] = ['action' => $action, 'account' => $accountId, 'message' => $message, 'success' => $success];
    }
}
