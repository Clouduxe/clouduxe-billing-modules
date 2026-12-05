<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/** Where a panel keeps each service's LinkState: a module table, the panel's service meta, or anything durable. */
interface LinkStore
{
    /** The service's state, or a new empty one when nothing is stored yet. */
    public function load(PanelRef $ref): LinkState;

    /**
     * Saves the state as one atomic step: under a row lock (or an equivalent compare-and-set), read what is stored,
     * call $state->absorb() with it, and write $state. Two requests that saved at the same moment then both keep
     * their generations, and an idempotency key is never used twice.
     */
    public function save(PanelRef $ref, LinkState $state): void;
}
