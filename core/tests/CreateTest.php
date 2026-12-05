<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

final class CreateTest extends TestCase
{
    private function spec(): OrderSpec
    {
        return new OrderSpec('vps-nvme-4-mumbai', 1, 'node1.acme.example', 'ubuntu-24.04');
    }

    private function gateway(array $answers = []): FakeGateway
    {
        return new FakeGateway($answers + [
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'createOrder' => Fixtures::order('paid'),
            'getService' => Fixtures::service(),
        ]);
    }

    public function testOrdersOnceWithReferenceMetadataAndDerivedKey(): void
    {
        $api = $this->gateway();
        $store = new MemoryLinkStore();
        $out = (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());

        $this->assertSame(['cxm1.whmcs.a1b2c3d4.18342.create.g0'], $api->keysFor('createOrder'));
        $order = $api->callsTo('createOrder')[0]['args'][0];
        $this->assertSame(['method' => 'wallet'], $order['payment']);
        $this->assertSame('whmcs:a1b2c3d4:18342', $order['reference']);
        $this->assertSame('whmcs:a1b2c3d4:18342', $order['items'][0]['reference']);
        $this->assertSame('18342', $order['items'][0]['metadata']['panelServiceId']);
        $this->assertSame('a1b2c3d4', $order['items'][0]['metadata']['panelInstall']);

        $state = $store->load(Fixtures::ref());
        $this->assertSame(Fixtures::ORDER_ID, $state->orderId);
        $this->assertSame(Fixtures::SERVICE_ID, $state->serviceId);
        $this->assertSame(Fixtures::ACTION_ID, $state->actionId);
        $this->assertSame(1, $state->generation('create'));
        $this->assertSame(Fixtures::SERVICE_ID, $out->serviceId);
        $this->assertStringContainsString('is paid', $out->adminMessage);
    }

    public function testARetryAfterALostAnswerReusesTheSameKey(): void
    {
        $api = $this->gateway(['createOrder#seq' => [new ApiFailure('createOrder', ApiFailure::CONNECTION), Fixtures::order('paid')]]);
        $store = new MemoryLinkStore();
        $m = new ServiceManager($api, $store);
        try {
            $m->create(Fixtures::ref(), $this->spec());
            $this->fail('expected the lost answer to surface');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::UNKNOWN, $e->retry);
            $this->assertStringContainsString('will not run twice', $e->getMessage());
        }
        $this->assertSame(0, $store->load(Fixtures::ref())->generation('create'));
        $m->create(Fixtures::ref(), $this->spec());
        $keys = $api->keysFor('createOrder');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1], 'the panel\'s retry must send the same Idempotency-Key');
    }

    public function testAFinalRefusalKeepsTheKeyAndOrdersNothing(): void
    {
        $api = $this->gateway(['createOrder' => FakeGateway::fail('createOrder', 'insufficient_credit', 402, 'payment_error')]);
        $store = new MemoryLinkStore();
        try {
            (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('insufficient_credit', $e->errorCode);
            $this->assertSame(ModuleException::FINAL, $e->retry);
        }
        $this->assertFalse($store->load(Fixtures::ref())->isLinked());
    }

    public function testAnAlreadyTiedServiceIsNotOrderedAgain(): void
    {
        $api = $this->gateway();
        $store = new MemoryLinkStore();
        $store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
        $out = (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
        $this->assertSame([], $api->callsTo('createOrder'));
        $this->assertStringContainsString('already tied', $out->adminMessage);
    }

    public function testAServiceFoundByReferenceIsAdoptedInsteadOfOrdered(): void
    {
        $api = $this->gateway(['listServicesByReference' => [Fixtures::service()]]);
        $store = new MemoryLinkStore();
        $out = (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
        $this->assertSame([], $api->callsTo('createOrder'));
        $this->assertSame(Fixtures::SERVICE_ID, $store->load(Fixtures::ref())->serviceId);
        $this->assertSame(1, $store->load(Fixtures::ref())->generation('create'), 'adopting moves the create key on');
        $this->assertStringContainsString('Nothing new was ordered', $out->adminMessage);
    }

    public function testAnotherInstallsServiceWithTheSameReferenceIsNotAdopted(): void
    {
        $other = Fixtures::ref(18342, 'zz99');
        $foreign = Fixtures::service(['metadata' => $other->metadata()]);
        $api = $this->gateway(['listServicesByReference' => [$foreign]]);
        (new ServiceManager($api, new MemoryLinkStore()))->create(Fixtures::ref(), $this->spec());
        $this->assertCount(1, $api->callsTo('createOrder'));
    }

    public function testATerminatedServiceFoundByReferenceIsIgnored(): void
    {
        $api = $this->gateway(['listServicesByReference' => [Fixtures::service(['status' => 'terminated'])]]);
        (new ServiceManager($api, new MemoryLinkStore()))->create(Fixtures::ref(), $this->spec());
        $this->assertCount(1, $api->callsTo('createOrder'));
    }

    public function testAHeldOrderFoundByReferenceIsAdopted(): void
    {
        $api = $this->gateway(['listOrdersByReference' => [Fixtures::order('held', null)]]);
        $store = new MemoryLinkStore();
        $out = (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
        $this->assertSame([], $api->callsTo('createOrder'));
        $state = $store->load(Fixtures::ref());
        $this->assertSame(Fixtures::ORDER_ID, $state->orderId);
        $this->assertNull($state->serviceId);
        $this->assertStringContainsString('waiting for a review', $out->adminMessage);
    }

    public function testCreatingAgainAfterTerminationOrdersWithANewKey(): void
    {
        $api = $this->gateway(['getService' => Fixtures::service(['status' => 'terminated'])]);
        $store = new MemoryLinkStore();
        $store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID, null, false, ['create' => 1, 'terminate' => 1]));
        (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
        $this->assertSame(['cxm1.whmcs.a1b2c3d4.18342.create.g1'], $api->keysFor('createOrder'));
    }

    public function testAKeyAlreadyUsedWithOtherSettingsMovesOn(): void
    {
        $api = $this->gateway(['createOrder' => FakeGateway::fail('createOrder', 'idempotency_mismatch', 422, 'idempotency_error')]);
        $store = new MemoryLinkStore();
        try {
            (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('idempotency_mismatch', $e->errorCode);
        }
        $this->assertSame(1, $store->load(Fixtures::ref())->generation('create'));
    }

    public function testAnOrderStillWaitingIsReportedNotReordered(): void
    {
        $api = $this->gateway(['getOrder' => Fixtures::order('held', null)]);
        $store = new MemoryLinkStore();
        $store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID));
        $out = (new ServiceManager($api, $store))->create(Fixtures::ref(), $this->spec());
        $this->assertSame([], $api->callsTo('createOrder'));
        $this->assertStringContainsString('held', $out->adminMessage);
    }

    public function testOrderingClosedOnTheApiSaysSoPlainly(): void
    {
        $api = $this->gateway(['createOrder' => new ApiFailure('createOrder', ApiFailure::NOT_AVAILABLE)]);
        try {
            (new ServiceManager($api, new MemoryLinkStore()))->create(Fixtures::ref(), $this->spec());
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('not open on the Clouduxe API', $e->getMessage());
        }
    }
}
