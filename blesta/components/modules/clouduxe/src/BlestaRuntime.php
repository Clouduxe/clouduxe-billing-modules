<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta;

/** Panel over the running Blesta: the storage for service lookups, and the module's own log() for the module log. */
final class BlestaRuntime implements Panel
{
    /**
     * @param \Closure(string, string, string, bool): void $logger Module::log($url, $data, $direction, $success)
     */
    public function __construct(private readonly BlestaStorage $storage, private readonly \Closure $logger)
    {
    }

    public function clientServiceIds(int $clientId, int $excludeServiceId, bool $includeSuspended = false): array
    {
        return $this->storage->clientServiceIds($clientId, $excludeServiceId, $includeSuspended);
    }

    public function log(string $action, array $data, string $response, bool $success): void
    {
        try {
            ($this->logger)('api.clouduxe.com|' . $action, (string) json_encode($data, JSON_UNESCAPED_SLASHES), 'input', true);
            ($this->logger)('api.clouduxe.com|' . $action, $response, 'output', $success);
        } catch (\Throwable) {
            // A log write that fails must not turn a finished action into an error.
        }
    }
}
