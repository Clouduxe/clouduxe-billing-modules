<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;

/**
 * The connection check needs a ServiceManager but never a service's link: this store holds none and refuses writes.
 */
final class NoLinks implements LinkStore
{
    public function load(PanelRef $ref): LinkState
    {
        return LinkState::fromArray([]);
    }

    public function save(PanelRef $ref, LinkState $state): void
    {
        throw new \LogicException('The Clouduxe admin page never writes a service link.');
    }
}
