<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/** Where a panel keeps each service's LinkState: a module table, the panel's service meta, or anything durable. */
interface LinkStore
{
    /** The service's state, or a new empty one when nothing is stored yet. */
    public function load(PanelRef $ref): LinkState;

    public function save(PanelRef $ref, LinkState $state): void;
}
