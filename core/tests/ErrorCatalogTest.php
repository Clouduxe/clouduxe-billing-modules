<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\ModuleException;
use PHPUnit\Framework\TestCase;

final class ErrorCatalogTest extends TestCase
{
    public function testMessagesComeFromTheCodeAndCarryTheRequestId(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('createOrder', 'insufficient_credit', 'payment_error', 402, 'req_123'));
        $this->assertStringContainsString('wallet credit does not cover this', $e->getMessage());
        $this->assertStringContainsString('ordering the server', $e->getMessage());
        $this->assertStringContainsString('insufficient_credit', $e->getMessage());
        $this->assertStringContainsString('request req_123', $e->getMessage());
        $this->assertSame(ModuleException::FINAL, $e->retry);
        $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $e->customerMessage);
        $this->assertStringNotContainsString('insufficient', $e->customerMessage, 'a customer never sees your account state');
    }

    public function testScopeMissingNamesTheScopeOfTheOperation(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('terminate', 'scope_missing', 'permission_error', 403, 'r1'));
        $this->assertStringContainsString('services:destructive', $e->getMessage());
    }

    public function testRetryRules(): void
    {
        $this->assertSame(ModuleException::UNKNOWN, ErrorCatalog::fromFailure(new ApiFailure('createOrder', ApiFailure::CONNECTION))->retry);
        $this->assertSame(ModuleException::UNKNOWN, ErrorCatalog::fromFailure(new ApiFailure('createOrder', 'outcome_unknown', 'api_error', 503))->retry);
        $later = ErrorCatalog::fromFailure(new ApiFailure('power', 'action_limit_reached', 'rate_limit_error', 429, 'r', 42.0));
        $this->assertSame(ModuleException::LATER, $later->retry);
        $this->assertStringContainsString('Wait about 42 seconds', $later->getMessage());
        $this->assertSame(ErrorCatalog::CUSTOMER_LATER, $later->customerMessage);
    }

    public function testAnUnknownCodeFallsBackByStatus(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('power', 'brand_new_code', 'api_error', 502, 'r9'));
        $this->assertSame(ModuleException::UNKNOWN, $e->retry);
        $this->assertStringContainsString('brand_new_code', $e->getMessage());
        $this->assertSame(ModuleException::FINAL, ErrorCatalog::fromFailure(new ApiFailure('power', 'other_new_code', 'invalid_request_error', 422))->retry);
    }

    public function testOddRequestIdsAndParamsAreLeftOut(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('createOrder', 'parameter_invalid', 'invalid_request_error', 400, "<script>", null, 'items[0].hostname'));
        $this->assertStringNotContainsString('<script>', $e->getMessage());
        $this->assertStringContainsString('field items[0].hostname', $e->getMessage());
        $this->assertNull($e->requestId);
    }
}
