<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests\Support;

use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;

/** A LinkStore in memory that, like a real one, stores plain arrays (so no object is shared between loads). */
final class MemoryLinkStore implements LinkStore
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];

    public int $saves = 0;

    public function load(PanelRef $ref): LinkState
    {
        return LinkState::fromArray($this->rows[$ref->reference()] ?? []);
    }

    public function save(PanelRef $ref, LinkState $state): void
    {
        $this->saves++;
        $state->absorb($this->load($ref));
        $this->rows[$ref->reference()] = $state->toArray();
    }

    public function put(PanelRef $ref, LinkState $state): void
    {
        $this->rows[$ref->reference()] = $state->toArray();
    }
}
