<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

use Clouduxe\Clouduxe;
use Clouduxe\ClouduxeObject;
use Clouduxe\Exception\ClouduxeException;
use Clouduxe\Exception\ConnectionError;
use Clouduxe\Transport;

/**
 * The Gateway over the Clouduxe PHP SDK. The SDK sends the Idempotency-Key it is given, retries what is safe to retry
 * (rate limits, server and edge errors, dropped connections) with backoff, and keeps the token out of dumps and traces.
 *
 * Ordering, plan changes and termination are called through the SDK methods orders->create, services->changePlan and
 * services->terminate. An SDK release that does not have them yet answers ApiFailure::NOT_AVAILABLE, so a module built
 * today starts working once those operations open, after an SDK update and with no change here.
 */
final class SdkGateway implements Gateway
{
    /** The API version these modules are written against. */
    public const API_VERSION = '2026-12-01';

    /** Lists are read to at most this many items: a panel never needs more for one reference. */
    private const LIST_CAP = 500;

    /** Per-call limits for a panel's web request: a short wait, a few retries, and no long Retry-After sleeps. */
    private const CLIENT_OPTIONS = ['timeout' => 30, 'maxRetries' => 2, 'maxRetryAfter' => 10];

    public function __construct(private readonly Clouduxe $cx)
    {
    }

    /**
     * Builds the gateway from an API token held in the panel's encrypted settings. The base URL is fixed to the
     * Clouduxe API, so a mistyped server hostname in a panel can never send the token anywhere else.
     *
     * $limits may lower the per-call limits for a panel that runs a hook under a hard time limit: timeout (seconds per
     * attempt), maxRetries and maxRetryAfter. Values above the defaults are ignored.
     *
     * @param array{timeout?: int, maxRetries?: int, maxRetryAfter?: int} $limits
     * @throws ModuleException when the token is missing or is not a Clouduxe API token
     */
    public static function connect(#[\SensitiveParameter] string $token, ?Transport $transport = null, array $limits = []): self
    {
        $token = trim($token);
        if ($token === '') {
            throw ModuleException::configuration('No Clouduxe API token is set. Add it to the server settings in your panel.');
        }
        if (preg_match('/\Acxk_(live|test)_[A-Za-z0-9]+\z/', $token) !== 1) {
            throw ModuleException::configuration('The Clouduxe API token is not valid: it starts with cxk_live_ or cxk_test_. Copy it again from the Clouduxe panel.');
        }
        $client = self::CLIENT_OPTIONS;
        foreach ($client as $name => $default) {
            // A timeout of 0 would mean no timeout at all in the HTTP client, so a timeout is at least 1 second.
            if (isset($limits[$name]) && is_int($limits[$name]) && $limits[$name] >= ($name === 'timeout' ? 1 : 0) && $limits[$name] < $default) {
                $client[$name] = $limits[$name];
            }
        }
        $options = ['apiKey' => $token, 'version' => self::API_VERSION] + $client;
        if ($transport !== null) {
            $options['transport'] = $transport;
        }
        try {
            return new self(new Clouduxe($options));
        } catch (\InvalidArgumentException) {
            throw ModuleException::configuration('The Clouduxe API token is not valid. Copy it again from the Clouduxe panel.');
        }
    }

    public function currentToken(): array
    {
        return $this->call('currentToken', fn () => $this->cx->apiTokens->getCurrent());
    }

    public function listPlans(?string $type = null): array
    {
        return $this->call('listPlans', fn () => $this->cx->plans->list($type === null ? [] : ['type' => $type]), true);
    }

    public function getPlan(string $planId): array
    {
        return $this->call('getPlan', fn () => $this->cx->plans->get($planId));
    }

    public function getAccount(): array
    {
        return $this->call('getAccount', fn () => $this->cx->account->get());
    }

    public function getWallet(): array
    {
        return $this->call('getWallet', fn () => $this->cx->wallet->get());
    }

    public function listServicesByReference(string $reference): array
    {
        return $this->call('listServicesByReference', fn () => $this->cx->services->list(['reference' => $reference, 'limit' => 100]), true);
    }

    public function listOrdersByReference(string $reference): array
    {
        return $this->call('listOrdersByReference', fn () => $this->cx->orders->list(['reference' => $reference, 'limit' => 100]), true);
    }

    public function getOrder(string $orderId): array
    {
        return $this->call('getOrder', fn () => $this->cx->orders->get($orderId));
    }

    public function getService(string $serviceId): array
    {
        return $this->call('getService', fn () => $this->cx->services->get($serviceId));
    }

    public function getUsage(string $serviceId): array
    {
        return $this->call('getUsage', fn () => $this->cx->services->getUsage($serviceId));
    }

    public function getAction(string $actionId): array
    {
        return $this->call('getAction', fn () => $this->cx->actions->get($actionId));
    }

    public function listPlanOptions(string $serviceId): array
    {
        return $this->call('listPlanOptions', fn () => $this->cx->services->listPlanOptions($serviceId), true);
    }

    public function listImages(string $serviceId): array
    {
        return $this->call('listImages', fn () => $this->cx->services->listImages($serviceId), true);
    }

    public function updateService(string $serviceId, array $changes, string $idempotencyKey): array
    {
        $body = array_intersect_key($changes, ['label' => true, 'reference' => true, 'metadata' => true]);
        return $this->call('updateService', fn () => $this->cx->services->update($serviceId, $body, ['idempotencyKey' => $idempotencyKey]));
    }

    public function power(string $serviceId, string $action, string $idempotencyKey): array
    {
        return $this->call('power', fn () => $this->cx->services->power($serviceId, ['action' => $action], ['idempotencyKey' => $idempotencyKey]));
    }

    public function reinstall(string $serviceId, array $request, string $idempotencyKey): array
    {
        // imageId, hostname and the SSH key ids from the product's settings (ids from the account owner's key library).
        $body = ['imageId' => (string) $request['imageId'], 'hostname' => (string) $request['hostname']];
        $keys = array_values(array_filter((array) ($request['sshKeyIds'] ?? []), 'is_string'));
        if ($keys !== []) {
            $body['sshKeyIds'] = $keys;
        }
        return $this->call('reinstall', fn () => $this->cx->services->reinstall($serviceId, $body, ['idempotencyKey' => $idempotencyKey]));
    }

    public function resetPasswordByEmail(string $serviceId, string $idempotencyKey): array
    {
        // Always email: the api delivery would put the password in the action's secret, and a panel must never hold it.
        return $this->call('resetPasswordByEmail', fn () => $this->cx->services->resetPassword($serviceId, ['delivery' => 'email'], ['idempotencyKey' => $idempotencyKey]));
    }

    public function createOrder(array $order, string $idempotencyKey): array
    {
        return $this->call('createOrder', function () use ($order, $idempotencyKey) {
            $this->requireMethod($this->cx->orders, 'create', 'createOrder');
            return $this->cx->orders->create($order, ['idempotencyKey' => $idempotencyKey]);
        });
    }

    public function changePlan(string $serviceId, string $planId, string $idempotencyKey): array
    {
        return $this->call('changePlan', function () use ($serviceId, $planId, $idempotencyKey) {
            $this->requireMethod($this->cx->services, 'changePlan', 'changePlan');
            return $this->cx->services->changePlan($serviceId, ['planId' => $planId], ['idempotencyKey' => $idempotencyKey]);
        });
    }

    public function terminate(string $serviceId, string $idempotencyKey): array
    {
        return $this->call('terminate', function () use ($serviceId, $idempotencyKey) {
            $this->requireMethod($this->cx->services, 'terminate', 'terminate');
            return $this->cx->services->terminate($serviceId, ['confirm' => $serviceId], ['idempotencyKey' => $idempotencyKey]);
        });
    }

    private function requireMethod(object $resource, string $method, string $operation): void
    {
        if (!method_exists($resource, $method)) {
            throw new ApiFailure($operation, ApiFailure::NOT_AVAILABLE);
        }
    }

    /**
     * Runs one SDK call and answers its JSON as arrays: a list's items (every page, up to LIST_CAP), or the object.
     * Every SDK error becomes an ApiFailure carrying the API's code, never its message.
     */
    private function call(string $operation, \Closure $fn, bool $list = false): array
    {
        try {
            $answer = $fn();
            if ($list) {
                $items = [];
                foreach ($answer as $item) {
                    $items[] = self::toArray($item);
                    if (count($items) >= self::LIST_CAP) {
                        break;
                    }
                }
                return $items;
            }
            return self::toArray($answer);
        } catch (ApiFailure $f) {
            throw $f;
        } catch (ConnectionError $e) {
            throw new ApiFailure($operation, ApiFailure::CONNECTION, null, null, null, null);
        } catch (ClouduxeException $e) {
            if ($e->errorCode === null) {
                throw new ApiFailure($operation, ApiFailure::BAD_ANSWER, $e->type, $e->status, $e->requestId, $e->retryAfter);
            }
            throw new ApiFailure($operation, $e->errorCode, $e->type, $e->status, $e->requestId, $e->retryAfter, $e->param);
        } catch (\InvalidArgumentException | \TypeError $e) {
            // Before LogicException: InvalidArgumentException is one. A value the SDK refused before sending.
            throw new ApiFailure($operation, ApiFailure::MODULE);
        } catch (\LogicException $e) {
            // The SDK answers LogicException for an operation its release does not carry.
            throw new ApiFailure($operation, ApiFailure::NOT_AVAILABLE);
        }
    }

    /** @return array<string, mixed> */
    private static function toArray(mixed $value): array
    {
        if ($value instanceof ClouduxeObject || $value instanceof \JsonSerializable) {
            $decoded = json_decode((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);
            return is_array($decoded) ? $decoded : [];
        }
        if (is_array($value)) {
            return $value;
        }
        throw new ApiFailure('decode', ApiFailure::BAD_ANSWER);
    }
}
