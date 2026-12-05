<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter;

/** What the extension needs from Paymenter itself, kept behind an interface so the logic is tested without Laravel. */
interface Panel
{
    /**
     * The ids of the user's other active services whose product uses this extension.
     *
     * @return list<int>
     */
    public function clientServiceIds(int $userId, int $excludeServiceId): array;

    /**
     * Writes one entry to the application log. $data is already scrubbed of secrets.
     *
     * @param array<string, mixed> $data
     */
    public function log(string $action, array $data, string $response, bool $success): void;
}
