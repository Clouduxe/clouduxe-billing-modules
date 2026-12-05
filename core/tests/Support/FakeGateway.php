<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests\Support;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\Gateway;

/**
 * A Gateway that answers from a script and records every call, with the Idempotency-Key of each write. No network.
 *
 * $answers maps an operation name to an answer: an array (returned), an ApiFailure (thrown), a Closure (called with
 * the call's arguments), or a list of those under the key "<operation>#seq" (one per call, the last repeated).
 */
final class FakeGateway implements Gateway
{
    /** @var list<array{op: string, args: array<int, mixed>}> */
    public array $calls = [];

    /** @param array<string, mixed> $answers */
    public function __construct(public array $answers = [])
    {
    }

    /** @return list<array{op: string, args: array<int, mixed>}> */
    public function callsTo(string $op): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['op'] === $op));
    }

    /** The Idempotency-Key of each write to $op, in order (the last argument of a write). */
    public function keysFor(string $op): array
    {
        return array_map(static fn (array $c): string => (string) end($c['args']), $this->callsTo($op));
    }

    public static function fail(string $op, string $code, ?int $status = 400, ?string $type = null): ApiFailure
    {
        return new ApiFailure($op, $code, $type, $status, 'req_' . $code);
    }

    private function answer(string $op, array $args): array
    {
        $this->calls[] = ['op' => $op, 'args' => $args];
        $seqKey = $op . '#seq';
        if (isset($this->answers[$seqKey]) && is_array($this->answers[$seqKey])) {
            $n = count($this->callsTo($op));
            $seq = $this->answers[$seqKey];
            $a = $seq[min($n, count($seq)) - 1];
        } elseif (array_key_exists($op, $this->answers)) {
            $a = $this->answers[$op];
        } else {
            throw new \LogicException('FakeGateway has no answer for ' . $op);
        }
        if ($a instanceof \Closure) {
            $a = $a(...$args);
        }
        if ($a instanceof ApiFailure) {
            throw $a;
        }
        return $a;
    }

    public function currentToken(): array
    {
        return $this->answer('currentToken', []);
    }

    public function listPlans(?string $type = null): array
    {
        return $this->answer('listPlans', [$type]);
    }

    public function getPlan(string $planId): array
    {
        return $this->answer('getPlan', [$planId]);
    }

    public function getAccount(): array
    {
        return $this->answer('getAccount', []);
    }

    public function getWallet(): array
    {
        return $this->answer('getWallet', []);
    }

    public function listServicesByReference(string $reference): array
    {
        return $this->answer('listServicesByReference', [$reference]);
    }

    public function listOrdersByReference(string $reference): array
    {
        return $this->answer('listOrdersByReference', [$reference]);
    }

    public function getOrder(string $orderId): array
    {
        return $this->answer('getOrder', [$orderId]);
    }

    public function getService(string $serviceId): array
    {
        return $this->answer('getService', [$serviceId]);
    }

    public function getUsage(string $serviceId): array
    {
        return $this->answer('getUsage', [$serviceId]);
    }

    public function getAction(string $actionId): array
    {
        return $this->answer('getAction', [$actionId]);
    }

    public function listPlanOptions(string $serviceId): array
    {
        return $this->answer('listPlanOptions', [$serviceId]);
    }

    public function listImages(string $serviceId): array
    {
        return $this->answer('listImages', [$serviceId]);
    }

    public function updateService(string $serviceId, array $changes, string $idempotencyKey): array
    {
        return $this->answer('updateService', [$serviceId, $changes, $idempotencyKey]);
    }

    public function power(string $serviceId, string $action, string $idempotencyKey): array
    {
        return $this->answer('power', [$serviceId, $action, $idempotencyKey]);
    }

    public function reinstall(string $serviceId, array $request, string $idempotencyKey): array
    {
        return $this->answer('reinstall', [$serviceId, $request, $idempotencyKey]);
    }

    public function resetPasswordByEmail(string $serviceId, string $idempotencyKey): array
    {
        return $this->answer('resetPasswordByEmail', [$serviceId, $idempotencyKey]);
    }

    public function createOrder(array $order, string $idempotencyKey): array
    {
        return $this->answer('createOrder', [$order, $idempotencyKey]);
    }

    public function changePlan(string $serviceId, string $planId, string $idempotencyKey): array
    {
        return $this->answer('changePlan', [$serviceId, $planId, $idempotencyKey]);
    }

    public function terminate(string $serviceId, string $idempotencyKey): array
    {
        return $this->answer('terminate', [$serviceId, $idempotencyKey]);
    }
}
