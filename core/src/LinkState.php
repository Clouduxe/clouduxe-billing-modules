<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * What a panel stores for one of its services: the Clouduxe order and service it is tied to, the panel-side suspension,
 * and one generation counter per action for the idempotency keys. A panel keeps it in its own storage (a module table,
 * service meta) through a LinkStore; toArray() and fromArray() give a plain array for that.
 */
final class LinkState
{
    /**
     * @param array<string, int> $generations action => generation
     */
    public function __construct(
        public ?string $orderId = null,
        public ?string $serviceId = null,
        public ?string $actionId = null,
        public bool $panelSuspended = false,
        public array $generations = [],
    ) {
    }

    public function generation(string $action): int
    {
        return $this->generations[$action] ?? 0;
    }

    /** Called once an action got a definite answer: the next request for this action is a new one, with a new key. */
    public function advance(string $action): void
    {
        $this->generations[$action] = $this->generation($action) + 1;
    }

    public function isLinked(): bool
    {
        return $this->serviceId !== null || $this->orderId !== null;
    }

    /** Forgets the Clouduxe service (after a termination) and keeps the counters, so no key is ever reused. */
    public function unlink(): void
    {
        $this->orderId = null;
        $this->serviceId = null;
        $this->actionId = null;
        $this->panelSuspended = false;
    }

    /** @return array{orderId: ?string, serviceId: ?string, actionId: ?string, panelSuspended: bool, generations: array<string, int>} */
    public function toArray(): array
    {
        return [
            'orderId' => $this->orderId,
            'serviceId' => $this->serviceId,
            'actionId' => $this->actionId,
            'panelSuspended' => $this->panelSuspended,
            'generations' => $this->generations,
        ];
    }

    public static function fromArray(array $a): self
    {
        $gens = [];
        foreach (is_array($a['generations'] ?? null) ? $a['generations'] : [] as $k => $v) {
            if (is_string($k) && (is_int($v) || (is_string($v) && ctype_digit($v)))) {
                $gens[$k] = (int) $v;
            }
        }
        return new self(
            self::id($a['orderId'] ?? null),
            self::id($a['serviceId'] ?? null),
            self::id($a['actionId'] ?? null),
            filter_var($a['panelSuspended'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $gens,
        );
    }

    private static function id(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
