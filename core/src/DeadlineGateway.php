<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * A Gateway that starts no new call once a deadline has passed. A panel that runs a hook under a hard time limit (a
 * queue job that is killed after 120 seconds) wraps its gateway in this, with a deadline well before that limit and an
 * SDK client whose own per-call limits fit the gap. A call refused here fails with ApiFailure::DEADLINE, which the
 * module reports as an unknown outcome: running the hook again reuses the same keys, so nothing runs twice.
 */
final class DeadlineGateway implements Gateway
{
    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private readonly float $deadline;

    /**
     * @param float                $seconds how long from now new calls may still start
     * @param (\Closure(): float)|null $clock   seconds as a float; microtime(true) when null
     */
    public function __construct(private readonly Gateway $inner, float $seconds, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->deadline = ($this->clock)() + $seconds;
    }

    private function check(string $operation): void
    {
        if (($this->clock)() >= $this->deadline) {
            throw new ApiFailure($operation, ApiFailure::DEADLINE);
        }
    }

    public function currentToken(): array
    {
        $this->check('currentToken');
        return $this->inner->currentToken();
    }

    public function listPlans(?string $type = null): array
    {
        $this->check('listPlans');
        return $this->inner->listPlans($type);
    }

    public function getPlan(string $planId): array
    {
        $this->check('getPlan');
        return $this->inner->getPlan($planId);
    }

    public function getAccount(): array
    {
        $this->check('getAccount');
        return $this->inner->getAccount();
    }

    public function getWallet(): array
    {
        $this->check('getWallet');
        return $this->inner->getWallet();
    }

    public function listServicesByReference(string $reference): array
    {
        $this->check('listServicesByReference');
        return $this->inner->listServicesByReference($reference);
    }

    public function listOrdersByReference(string $reference): array
    {
        $this->check('listOrdersByReference');
        return $this->inner->listOrdersByReference($reference);
    }

    public function getOrder(string $orderId): array
    {
        $this->check('getOrder');
        return $this->inner->getOrder($orderId);
    }

    public function getService(string $serviceId): array
    {
        $this->check('getService');
        return $this->inner->getService($serviceId);
    }

    public function getUsage(string $serviceId): array
    {
        $this->check('getUsage');
        return $this->inner->getUsage($serviceId);
    }

    public function getAction(string $actionId): array
    {
        $this->check('getAction');
        return $this->inner->getAction($actionId);
    }

    public function listPlanOptions(string $serviceId): array
    {
        $this->check('listPlanOptions');
        return $this->inner->listPlanOptions($serviceId);
    }

    public function listImages(string $serviceId): array
    {
        $this->check('listImages');
        return $this->inner->listImages($serviceId);
    }

    public function updateService(string $serviceId, array $changes, string $idempotencyKey): array
    {
        $this->check('updateService');
        return $this->inner->updateService($serviceId, $changes, $idempotencyKey);
    }

    public function power(string $serviceId, string $action, string $idempotencyKey): array
    {
        $this->check('power');
        return $this->inner->power($serviceId, $action, $idempotencyKey);
    }

    public function reinstall(string $serviceId, array $request, string $idempotencyKey): array
    {
        $this->check('reinstall');
        return $this->inner->reinstall($serviceId, $request, $idempotencyKey);
    }

    public function resetPasswordByEmail(string $serviceId, string $idempotencyKey): array
    {
        $this->check('resetPasswordByEmail');
        return $this->inner->resetPasswordByEmail($serviceId, $idempotencyKey);
    }

    public function createOrder(array $order, string $idempotencyKey): array
    {
        $this->check('createOrder');
        return $this->inner->createOrder($order, $idempotencyKey);
    }

    public function changePlan(string $serviceId, string $planId, string $idempotencyKey): array
    {
        $this->check('changePlan');
        return $this->inner->changePlan($serviceId, $planId, $idempotencyKey);
    }

    public function terminate(string $serviceId, string $idempotencyKey): array
    {
        $this->check('terminate');
        return $this->inner->terminate($serviceId, $idempotencyKey);
    }
}
