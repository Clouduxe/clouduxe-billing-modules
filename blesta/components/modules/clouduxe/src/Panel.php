<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta;

/** What the module needs from Blesta itself, kept behind an interface so the module logic is tested without Blesta. */
interface Panel
{
    /**
     * The ids of the client's other active services whose package uses this module; with $includeSuspended also the
     * suspended ones.
     *
     * @return list<int>
     */
    public function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array;

    /**
     * Writes one entry to Blesta's module log. $data is already scrubbed of secrets.
     *
     * @param array<string, mixed> $data
     */
    public function log(string $action, array $data, string $response, bool $success): void;
}
