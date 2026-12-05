<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\RecordingTransport;
use Clouduxe\Clouduxe;
use Clouduxe\TransportFailure;
use PHPUnit\Framework\TestCase;

/** The real SDK, with only its Transport replaced: proves what goes on the wire. */
final class SdkGatewayTest extends TestCase
{
    private const TOKEN = 'cxk_test_abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJ';

    private function gateway(RecordingTransport $t): SdkGateway
    {
        return new SdkGateway(new Clouduxe(['apiKey' => self::TOKEN, 'version' => SdkGateway::API_VERSION, 'transport' => $t, 'maxRetries' => 0]));
    }

    public function testPowerSendsTheDerivedIdempotencyKey(): void
    {
        $t = new RecordingTransport([RecordingTransport::json(202, Fixtures::action('restart'))]);
        $out = $this->gateway($t)->power(Fixtures::SERVICE_ID, 'restart', 'cxm1.whmcs.a1b2c3d4.18342.power-restart.g0');
        $this->assertSame('restart', $out['type']);
        $r = $t->requests[0];
        $this->assertSame('POST', $r->method);
        $this->assertSame('https://api.clouduxe.com/v1/services/' . Fixtures::SERVICE_ID . '/power', $r->url);
        $this->assertSame('cxm1.whmcs.a1b2c3d4.18342.power-restart.g0', RecordingTransport::header($r, 'Idempotency-Key'));
        $this->assertSame(SdkGateway::API_VERSION, RecordingTransport::header($r, 'Clouduxe-Version'));
        $this->assertSame(['action' => 'restart'], json_decode((string) $r->body, true));
    }

    public function testUpdateServiceSendsOnlyBookkeepingFields(): void
    {
        $t = new RecordingTransport([RecordingTransport::json(200, Fixtures::service())]);
        $this->gateway($t)->updateService(Fixtures::SERVICE_ID, ['metadata' => ['panelSuspended' => '1'], 'status' => 'x'], 'k1');
        $this->assertSame('PATCH', $t->requests[0]->method);
        $this->assertSame(['metadata' => ['panelSuspended' => '1']], json_decode((string) $t->requests[0]->body, true));
        $this->assertSame('k1', RecordingTransport::header($t->requests[0], 'Idempotency-Key'));
    }

    public function testResetPasswordIsAlwaysByEmail(): void
    {
        $t = new RecordingTransport([RecordingTransport::json(202, Fixtures::action('reset_password'))]);
        $this->gateway($t)->resetPasswordByEmail(Fixtures::SERVICE_ID, 'k2');
        $this->assertSame(['delivery' => 'email'], json_decode((string) $t->requests[0]->body, true));
    }

    public function testErrorsCarryTheCodeNotTheMessage(): void
    {
        $t = new RecordingTransport([RecordingTransport::error(409, 'conflict_error', 'service_building')]);
        try {
            $this->gateway($t)->power(Fixtures::SERVICE_ID, 'boot', 'k3');
            $this->fail('expected a failure');
        } catch (ApiFailure $f) {
            $this->assertSame('service_building', $f->errorCode);
            $this->assertSame(409, $f->status);
            $this->assertSame('req_service_building', $f->requestId);
            $this->assertSame('power', $f->operation);
            $this->assertStringNotContainsString('API sentence', $f->getMessage());
            $this->assertNull($f->getPrevious());
        }
    }

    public function testAccountAndWalletAreRead(): void
    {
        $t = new RecordingTransport([
            RecordingTransport::json(200, ['object' => 'account', 'id' => 'acc_1', 'displayName' => 'Acme', 'status' => 'active', 'company' => null, 'billingCountry' => 'IN', 'billingCurrency' => 'INR', 'billingCurrencyUnknownReason' => null, 'apiOrdering' => true, 'serviceEmailsForApiOrders' => true, 'livemode' => true]),
            RecordingTransport::json(200, ['object' => 'wallet', 'balances' => [['amount' => 250000, 'currency' => 'INR']], 'topUpCurrency' => 'INR', 'livemode' => true]),
            RecordingTransport::error(403, 'permission_error', 'scope_missing'),
        ]);
        $g = $this->gateway($t);
        $this->assertSame('INR', $g->getAccount()['billingCurrency']);
        $this->assertSame(250000, $g->getWallet()['balances'][0]['amount']);
        $this->assertSame('https://api.clouduxe.com/v1/account', $t->requests[0]->url);
        $this->assertSame('https://api.clouduxe.com/v1/wallet', $t->requests[1]->url);
        $this->assertSame('GET', $t->requests[1]->method);
        try {
            $g->getWallet();
            $this->fail('expected a failure');
        } catch (ApiFailure $f) {
            $this->assertSame('scope_missing', $f->errorCode);
            $this->assertSame('getWallet', $f->operation);
        }
    }

    public function testNoAnswerIsAConnectionFailure(): void
    {
        $t = new RecordingTransport([new TransportFailure('timed out', true)]);
        try {
            $this->gateway($t)->power(Fixtures::SERVICE_ID, 'boot', 'k4');
            $this->fail('expected a failure');
        } catch (ApiFailure $f) {
            $this->assertTrue($f->isConnection());
        }
    }

    public function testListsAreReadAcrossPagesWithTheReference(): void
    {
        $t = new RecordingTransport([
            RecordingTransport::json(200, ['object' => 'list', 'data' => [Fixtures::service()], 'hasMore' => true, 'nextCursor' => 'cur2']),
            RecordingTransport::json(200, ['object' => 'list', 'data' => [Fixtures::service(['id' => 'second'])], 'hasMore' => false, 'nextCursor' => null]),
        ]);
        $items = $this->gateway($t)->listServicesByReference('whmcs:a1b2c3d4:18342');
        $this->assertSame([Fixtures::SERVICE_ID, 'second'], array_column($items, 'id'));
        $this->assertStringContainsString('reference=whmcs%3Aa1b2c3d4%3A18342', $t->requests[0]->url);
        $this->assertStringContainsString('cursor=cur2', $t->requests[1]->url);
        $this->assertSame('18342', $items[0]['metadata']['panelServiceId']);
    }

    public function testClosedOperationsAnswerNotAvailableUntilTheSdkHasThem(): void
    {
        $t = new RecordingTransport([RecordingTransport::json(201, Fixtures::order())]);
        $g = $this->gateway($t);
        $cx = new Clouduxe(['apiKey' => self::TOKEN, 'transport' => $t]);
        $cases = [
            ['createOrder', method_exists($cx->orders, 'create'), fn () => $g->createOrder(['items' => []], 'k5')],
            ['changePlan', method_exists($cx->services, 'changePlan'), fn () => $g->changePlan(Fixtures::SERVICE_ID, 'vps-nvme-8-mumbai', 'k6')],
            ['terminate', method_exists($cx->services, 'terminate'), fn () => $g->terminate(Fixtures::SERVICE_ID, 'k7')],
        ];
        foreach ($cases as [$op, $present, $call]) {
            $before = count($t->requests);
            try {
                $call();
                $this->assertTrue($present, $op . ' answered without an SDK method');
                $this->assertNotNull(RecordingTransport::header($t->requests[$before], 'Idempotency-Key'));
            } catch (ApiFailure $f) {
                if ($present) {
                    // With the method present, the fake answer may not fit; what matters is that a request went out.
                    $this->assertGreaterThan($before, count($t->requests));
                    continue;
                }
                $this->assertSame(ApiFailure::NOT_AVAILABLE, $f->errorCode, $op);
                $this->assertSame($before, count($t->requests), $op . ' must send nothing');
            }
        }
    }

    public function testConnectRefusesAMissingOrForeignToken(): void
    {
        foreach (['', '   ', 'sk_live_123', 'cxk_live_bad token'] as $bad) {
            try {
                SdkGateway::connect($bad);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('cx_configuration', $e->errorCode);
                $this->assertStringNotContainsString('sk_live_123', $e->getMessage());
            }
        }
        $this->assertInstanceOf(SdkGateway::class, SdkGateway::connect(self::TOKEN, new RecordingTransport([])));
    }

    public function testConnectLimitsCanOnlyBeLowered(): void
    {
        $send = static function (array $limits): RecordingTransport {
            $t = new RecordingTransport([RecordingTransport::json(200, Fixtures::service())]);
            SdkGateway::connect(self::TOKEN, $t, $limits)->getService(Fixtures::SERVICE_ID);
            return $t;
        };
        $this->assertSame(15.0, (float) $send(['timeout' => 15])->requests[0]->timeout, 'a panel under a hard time limit lowers it');
        $this->assertSame(30.0, (float) $send(['timeout' => 90])->requests[0]->timeout, 'never raised above the default');
        $this->assertSame(30.0, (float) $send(['timeout' => 0])->requests[0]->timeout, 'never 0, which would mean no timeout at all');
    }
}
