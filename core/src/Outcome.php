<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/** A successful action: what to tell the admin, what to tell your customer, and the Clouduxe action it started. */
final class Outcome
{
    public function __construct(
        public readonly string $adminMessage,
        public readonly string $customerMessage,
        public readonly ?string $actionId = null,
        public readonly ?string $serviceId = null,
        public readonly ?string $orderId = null,
    ) {
    }
}
