<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs;

use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\UsageView;

/** What the module needs from WHMCS beyond its hook parameters. WhmcsRuntime is the real one; tests use a fake. */
interface Panel
{
    public function billingCycle(int $serviceId): ?string;

    public function syncAddresses(int $serviceId, ServiceView $view): void;

    public function syncUsage(int $serviceId, UsageView $usage): void;

    /** @return list<array{id: int, userid: int}> */
    public function servicesOnServer(int $serverId): array;

    /**
     * The client's other active WHMCS services that use this module (never another client's); with
     * $includeSuspended also the suspended ones.
     *
     * @return list<int>
     */
    public function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array;

    /** The secret for the module's own form tokens. */
    public function formSecret(): string;

    /** The visitor's PHP session id, or an empty string with no session. */
    public function sessionId(): string;

    /**
     * Writes one entry to WHMCS's module log. $request and $response are already scrubbed; $secrets are strings WHMCS
     * must mask wherever they appear.
     *
     * @param list<string> $secrets
     */
    public function log(string $action, array $request, string $response, array $secrets): void;
}
