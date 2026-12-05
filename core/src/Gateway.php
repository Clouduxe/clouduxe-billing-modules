<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Every Clouduxe API operation the modules use, and nothing else. Answers are the API's JSON objects as associative
 * arrays. Every failure is an ApiFailure: an implementation never lets another exception through, and never puts the
 * API's own message text in it.
 *
 * Every write takes the Idempotency-Key the core derived for it (see IdempotencyKey), so a retried write never runs
 * twice. SdkGateway is the implementation over the Clouduxe PHP SDK; tests use a fake.
 */
interface Gateway
{
    /** The token in use (GET /api-tokens/current): its scopes and whether it is live. */
    public function currentToken(): array;

    /**
     * Plans that can be ordered (GET /plans), optionally of one type.
     *
     * @return list<array<string, mixed>>
     */
    public function listPlans(?string $type = null): array;

    /** One plan with its orderForm (GET /plans/{planId}). */
    public function getPlan(string $planId): array;

    /** The account the token belongs to (GET /account): its billing currency and whether API ordering is on. */
    public function getAccount(): array;

    /** The wallet credit (GET /wallet): one balance per currency. */
    public function getWallet(): array;

    /**
     * Services carrying this reference (GET /services?reference=), every page, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listServicesByReference(string $reference): array;

    /**
     * Orders carrying this reference (GET /orders?reference=), every page, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listOrdersByReference(string $reference): array;

    public function getOrder(string $orderId): array;

    public function getService(string $serviceId): array;

    public function getUsage(string $serviceId): array;

    public function getAction(string $actionId): array;

    /** @return list<array<string, mixed>> */
    public function listPlanOptions(string $serviceId): array;

    /** @return list<array<string, mixed>> */
    public function listImages(string $serviceId): array;

    /**
     * PATCH /services/{serviceId}: label, reference and metadata only.
     *
     * @param array{label?: ?string, reference?: ?string, metadata?: array<string, ?string>} $changes
     */
    public function updateService(string $serviceId, array $changes, string $idempotencyKey): array;

    /** POST /services/{serviceId}/power with boot, shutdown, restart or poweroff. Answers the action. */
    public function power(string $serviceId, string $action, string $idempotencyKey): array;

    /**
     * POST /services/{serviceId}/reinstall. Answers the action. The modules always send SSH key ids and only Linux
     * images, so the build sets no password; any secret an action holds is never read.
     *
     * @param array{imageId: string, hostname: string, sshKeyIds?: list<string>} $request
     */
    public function reinstall(string $serviceId, array $request, string $idempotencyKey): array;

    /** POST /services/{serviceId}/reset-password, always with delivery email. Answers the action. */
    public function resetPasswordByEmail(string $serviceId, string $idempotencyKey): array;

    /** POST /orders (createOrder), paid from wallet credit. Answers the order. */
    public function createOrder(array $order, string $idempotencyKey): array;

    /** POST /services/{serviceId}/plan-change. Answers the plan_change action. */
    public function changePlan(string $serviceId, string $planId, string $idempotencyKey): array;

    /** POST /services/{serviceId}/terminate, confirmed with the service's own id. Answers the terminate action. */
    public function terminate(string $serviceId, string $idempotencyKey): array;
}
