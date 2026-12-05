<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * What a module shows when an action does not succeed. getMessage() is the admin message: plain words, the stable error
 * code, and the request id to quote to Clouduxe support. customerMessage is safe to show your customers: it never
 * names a code, a token, an account balance or anything about your Clouduxe account.
 */
final class ModuleException extends \RuntimeException
{
    /** The outcome is final: running the same action again gives the same answer until something changes. */
    public const FINAL = 'final';

    /** Running the same action again later is expected to work (a rate limit, a pause, a build still running). */
    public const LATER = 'later';

    /** No answer arrived, so the outcome is not known. Running the action again is safe: it never runs twice. */
    public const UNKNOWN = 'unknown';

    public function __construct(
        string $adminMessage,
        public readonly string $customerMessage,
        public readonly string $errorCode,
        public readonly string $retry = self::FINAL,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
    ) {
        parent::__construct($adminMessage);
    }

    public static function configuration(string $adminMessage): self
    {
        return new self($adminMessage, ErrorCatalog::CUSTOMER_GENERIC, 'cx_configuration');
    }

    public static function refused(string $adminMessage, string $customerMessage, string $code = 'cx_refused'): self
    {
        return new self($adminMessage, $customerMessage, $code);
    }

    public function adminMessage(): string
    {
        return $this->getMessage();
    }
}
