<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests\Support;

use Clouduxe\HttpRequest;
use Clouduxe\HttpResponse;
use Clouduxe\Transport;
use Clouduxe\TransportFailure;

/** The SDK's boundary: a Transport that answers from a list and records every request. No network. */
final class RecordingTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @param list<HttpResponse|TransportFailure> $answers one per request, the last repeated */
    public function __construct(private array $answers)
    {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $a = $this->answers[min(count($this->requests), count($this->answers)) - 1];
        if ($a instanceof TransportFailure) {
            throw $a;
        }
        return $a;
    }

    public static function json(int $status, array $data, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, array_change_key_case($headers, CASE_LOWER) + ['content-type' => 'application/json'], (string) json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    public static function error(int $status, string $type, string $code): HttpResponse
    {
        return self::json($status, ['error' => [
            'type' => $type,
            'code' => $code,
            'message' => 'An API sentence that may change at any time.',
            'param' => null,
            'requestId' => 'req_' . $code,
            'docUrl' => 'https://docs.clouduxe.com/api/errors#' . $code,
        ]], ['x-request-id' => 'req_' . $code]);
    }

    /** The request's header value by name, without case. */
    public static function header(HttpRequest $r, string $name): ?string
    {
        foreach ($r->headerLines() as $line) {
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            if (strcasecmp(trim($k), $name) === 0) {
                return trim($v);
            }
        }
        return null;
    }
}
