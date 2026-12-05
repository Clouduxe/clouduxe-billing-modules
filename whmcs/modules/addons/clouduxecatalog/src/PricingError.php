<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * A choice on the Clouduxe admin page that cannot be used as it is. The message is written for the host: what is
 * wrong and what to do, never a code or a stack trace.
 */
final class PricingError extends \RuntimeException
{
}
