<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * A Gateway call that did not succeed. It carries the API's stable error code and the facts needed to decide what to
 * do next, never the API's own message (that text may change at any time and is not meant for a panel's screens).
 */
final class ApiFailure extends \RuntimeException
{
    /** No answer arrived (a timeout or a network error): the write may or may not have happened. */
    public const CONNECTION = 'cx_connection';

    /** The installed SDK has no such operation yet (an API feature that is not open). */
    public const NOT_AVAILABLE = 'cx_not_available';

    /** The answer could not be read (not JSON, or not the expected shape). */
    public const BAD_ANSWER = 'cx_bad_answer';

    /** Not sent: the panel's time limit for this job was close, so no new call was started (see DeadlineGateway). */
    public const DEADLINE = 'cx_deadline';

    /** The module itself was misused (a bug); never an API answer. */
    public const MODULE = 'cx_module';

    /**
     * @param string      $operation  the Gateway method, such as createOrder
     * @param string      $errorCode  the API's code (insufficient_credit), or one of this class's own constants
     * @param string|null $type       the API's error type (payment_error), or null with no error envelope
     * @param int|null    $status     the HTTP status, or null when no answer arrived
     * @param string|null $requestId  the request id, to quote to Clouduxe support
     * @param float|null  $retryAfter Retry-After in seconds, or null
     */
    public function __construct(
        public readonly string $operation,
        public readonly string $errorCode,
        public readonly ?string $type = null,
        public readonly ?int $status = null,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        public readonly ?string $param = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($operation . ' failed: ' . $errorCode . ($status !== null ? ' (HTTP ' . $status . ')' : ''), $status ?? 0, $previous);
    }

    public function isConnection(): bool
    {
        return $this->errorCode === self::CONNECTION;
    }
}
