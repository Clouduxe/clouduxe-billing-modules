<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * What a panel stores for one of its services: the Clouduxe order and service it is tied to, the panel-side suspension,
 * the plan change last asked for, a proxy's origin as ordered, and one generation counter per action for the
 * idempotency keys. A panel keeps it in its own storage (a module table, service meta) through a LinkStore; toArray()
 * and fromArray() give a plain array for that.
 *
 * Two requests for the same service (a cron suspension and a client-area page, say) can each hold a copy. absorb()
 * merges the stored copy into this one before it is saved: every generation keeps the highest value either copy has,
 * so a key is never used twice, and each other field keeps the value this copy set, or else the stored one.
 */
final class LinkState
{
    private const FIELDS = ['orderId', 'serviceId', 'actionId', 'panelSuspended', 'planRequested', 'planActionId', 'originIp', 'originPort'];

    /** @var array<string, mixed> the fields as they were loaded (or last saved), to tell what this copy changed */
    private array $base;

    /**
     * @param array<string, int> $generations action => generation
     */
    public function __construct(
        public ?string $orderId = null,
        public ?string $serviceId = null,
        public ?string $actionId = null,
        public bool $panelSuspended = false,
        public array $generations = [],
        public ?string $planRequested = null,
        public ?string $planActionId = null,
        public ?string $originIp = null,
        public ?int $originPort = null,
    ) {
        $this->base = $this->fields();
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
        $this->planRequested = null;
        $this->planActionId = null;
        $this->originIp = null;
        $this->originPort = null;
    }

    /**
     * Merges the stored state into this one, before this one is saved over it: generations take the highest of both;
     * a field this copy did not change since it was loaded takes the stored value. Afterwards this copy counts as
     * freshly loaded.
     */
    public function absorb(self $stored): void
    {
        foreach ($stored->generations as $action => $gen) {
            if ($gen > $this->generation($action)) {
                $this->generations[$action] = $gen;
            }
        }
        $mine = $this->fields();
        $theirs = $stored->fields();
        foreach (self::FIELDS as $f) {
            if ($mine[$f] === $this->base[$f]) {
                $this->{$f} = $theirs[$f];
            }
        }
        $this->base = $this->fields();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->fields() + ['generations' => $this->generations];
    }

    public static function fromArray(array $a): self
    {
        $gens = [];
        foreach (is_array($a['generations'] ?? null) ? $a['generations'] : [] as $k => $v) {
            if (is_string($k) && (is_int($v) || (is_string($v) && ctype_digit($v)))) {
                $gens[$k] = (int) $v;
            }
        }
        $port = $a['originPort'] ?? null;
        $port = is_int($port) || (is_string($port) && ctype_digit($port)) ? (int) $port : null;
        return new self(
            self::id($a['orderId'] ?? null),
            self::id($a['serviceId'] ?? null),
            self::id($a['actionId'] ?? null),
            filter_var($a['panelSuspended'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $gens,
            self::id($a['planRequested'] ?? null),
            self::id($a['planActionId'] ?? null),
            self::id($a['originIp'] ?? null),
            $port !== null && $port >= 1 && $port <= 65535 ? $port : null,
        );
    }

    /** @return array<string, mixed> */
    private function fields(): array
    {
        $out = [];
        foreach (self::FIELDS as $f) {
            $out[$f] = $this->{$f};
        }
        return $out;
    }

    private static function id(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
