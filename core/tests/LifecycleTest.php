<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

final class LifecycleTest extends TestCase
{
    private MemoryLinkStore $store;

    protected function setUp(): void
    {
        $this->store = new MemoryLinkStore();
        $this->store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    /** A fake clock: sleeping moves it on, so no test ever waits. */
    private float $now = 1000.0;

    /** @var list<int> */
    private array $slept = [];

    private function manager(FakeGateway $api, ?\Closure $guard = null, int $wait = 20): ServiceManager
    {
        return new ServiceManager(
            $api,
            $this->store,
            $guard,
            $wait,
            function (int $s): void {
                $this->slept[] = $s;
                $this->now += $s;
            },
            fn (): float => $this->now,
        );
    }

    private function gateway(array $answers = []): FakeGateway
    {
        return new FakeGateway($answers + [
            'getService' => Fixtures::service(),
            'updateService' => Fixtures::service(),
            'power' => fn (string $id, string $action): array => Fixtures::action($action),
            'getAction' => Fixtures::action('poweroff', 'succeeded'),
            'terminate' => Fixtures::action('terminate'),
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
        ]);
    }

    private const KEYS = ['0b5e2c4a-8f1d-4e3b-9a6c-7d2f1e0b3c4a'];

    public function testSuspendMarksThenPowersOff(): void
    {
        $api = $this->gateway();
        $out = $this->manager($api)->suspend(Fixtures::ref());
        $update = $api->callsTo('updateService')[0]['args'];
        $this->assertSame(['metadata' => ['panelSuspended' => '1']], $update[1]);
        $this->assertSame('poweroff', $api->callsTo('power')[0]['args'][1]);
        $this->assertTrue($this->store->load(Fixtures::ref())->panelSuspended);
        $this->assertStringContainsString('powered off', $out->adminMessage);
    }

    public function testSuspendUnsuspendSuspendUsesFreshKeysEachTime(): void
    {
        $suspended = Fixtures::service(['metadata' => Fixtures::ref()->metadata() + ['panelSuspended' => '1'], 'server' => ['powerState' => 'stopped'] + Fixtures::service()['server']]);
        $api = $this->gateway(['getService#seq' => [Fixtures::service(), $suspended, Fixtures::service()]]);
        $m = $this->manager($api);
        $m->suspend(Fixtures::ref());
        $m->unsuspend(Fixtures::ref(), []);
        $m->suspend(Fixtures::ref());
        $keys = $api->keysFor('updateService');
        $this->assertSame([
            'cxm1.whmcs.a1b2c3d4.18342.suspend-mark.g0',
            'cxm1.whmcs.a1b2c3d4.18342.unsuspend-mark.g0',
            'cxm1.whmcs.a1b2c3d4.18342.suspend-mark.g1',
        ], $keys);
        $this->assertSame(['poweroff', 'boot', 'poweroff'], array_map(static fn (array $c): string => $c['args'][1], $api->callsTo('power')));
        $this->assertSame(['metadata' => ['panelSuspended' => null]], $api->callsTo('updateService')[1]['args'][1]);
    }

    public function testSuspendingAProxyOnlyMarksIt(): void
    {
        $api = $this->gateway(['getService' => Fixtures::service(['type' => 'proxy', 'server' => null, 'region' => null])]);
        $out = $this->manager($api)->suspend(Fixtures::ref());
        $this->assertSame([], $api->callsTo('power'));
        $this->assertCount(1, $api->callsTo('updateService'));
        $this->assertStringContainsString('keeps protecting traffic', $out->adminMessage);
    }

    public function testUnsuspendTellsTheAdminWhenClouduxeHoldsTheSuspension(): void
    {
        $api = $this->gateway(['getService' => Fixtures::service(['status' => 'suspended', 'suspensionReason' => 'overdue'])]);
        $this->store->put(Fixtures::ref(), new LinkState(null, Fixtures::SERVICE_ID, null, true));
        try {
            $this->manager($api)->unsuspend(Fixtures::ref(), []);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('overdue', $e->getMessage());
        }
        $this->assertTrue($this->store->load(Fixtures::ref())->panelSuspended, 'the panel mark stays while the unsuspend is refused');
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $api->callsTo('power'));
    }

    public function testCustomerPowerIsBlockedWhileSuspendedButTheAdminsIsNot(): void
    {
        $this->store->put(Fixtures::ref(), new LinkState(null, Fixtures::SERVICE_ID, null, true));
        $api = $this->gateway();
        try {
            $this->manager($api)->power(Fixtures::ref(), 'boot', true);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame(ErrorCatalog::CUSTOMER_SUSPENDED, $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('power'));
        $this->manager($api)->power(Fixtures::ref(), 'boot');
        $this->assertCount(1, $api->callsTo('power'));
    }

    public function testEachPowerPressIsANewRequest(): void
    {
        $api = $this->gateway();
        $m = $this->manager($api);
        $m->power(Fixtures::ref(), 'restart', true);
        $m->power(Fixtures::ref(), 'restart', true);
        $this->assertSame(['cxm1.whmcs.a1b2c3d4.18342.power-restart.g0', 'cxm1.whmcs.a1b2c3d4.18342.power-restart.g1'], $api->keysFor('power'));
    }

    public function testPowerNeedsAnActiveServer(): void
    {
        $api = $this->gateway(['getService' => Fixtures::service(['status' => 'provisioning'])]);
        try {
            $this->manager($api)->power(Fixtures::ref(), 'boot', true);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame(ErrorCatalog::CUSTOMER_BUILDING, $e->customerMessage);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->manager($api)->power(Fixtures::ref(), 'explode');
    }

    public function testTerminateConfirmsAndMovesTheCreateKeyOn(): void
    {
        $api = $this->gateway();
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertSame([Fixtures::SERVICE_ID, 'cxm1.whmcs.a1b2c3d4.18342.terminate.g0'], $api->callsTo('terminate')[0]['args']);
        $this->assertSame(1, $this->store->load(Fixtures::ref())->generation('create'));
        $this->assertStringContainsString('not refunded', $out->adminMessage);
    }

    public function testTerminateOfSomethingNeverOrderedSucceeds(): void
    {
        $this->store->rows = [];
        $api = $this->gateway();
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertCount(1, $api->callsTo('listServicesByReference'), 'Clouduxe is looked up before answering');
        $this->assertCount(1, $api->callsTo('listOrdersByReference'));
        $this->assertStringContainsString('no Clouduxe service or open order', $out->adminMessage);
    }

    public function testTerminateWhenAlreadyTerminating(): void
    {
        $api = $this->gateway(['terminate' => FakeGateway::fail('terminate', 'termination_pending', 409, 'conflict_error')]);
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertStringContainsString('Already being terminated', $out->adminMessage);
        $api2 = $this->gateway(['getService' => Fixtures::service(['status' => 'terminated'])]);
        $this->manager($api2)->terminate(Fixtures::ref());
        $this->assertSame([], $api2->callsTo('terminate'));
    }

    public function testTerminateOfAnOrderStillWaitingIsRefused(): void
    {
        $this->store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID));
        $api = $this->gateway(['getOrder' => Fixtures::order('held', null)]);
        $this->expectException(ModuleException::class);
        $this->manager($api)->terminate(Fixtures::ref());
    }

    public function testChangePlanChecksTheOptionsFirst(): void
    {
        $api = $this->gateway([
            'listPlanOptions' => [['object' => 'plan_option', 'planId' => 'vps-nvme-8-mumbai', 'name' => 'VPS NVMe 8', 'kind' => 'upgrade']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
        $m = $this->manager($api);
        try {
            $m->changePlan(Fixtures::ref(), 'vps-nvme-2-mumbai', []);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('plan_change_not_allowed', $e->errorCode);
            $this->assertStringContainsString('vps-nvme-8-mumbai', $e->getMessage());
        }
        $out = $m->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $this->assertSame([Fixtures::SERVICE_ID, 'vps-nvme-8-mumbai', 'cxm1.whmcs.a1b2c3d4.18342.plan-' . substr(hash('sha256', 'vps-nvme-8-mumbai'), 0, 16) . '.g0'], $api->callsTo('changePlan')[0]['args']);
        $this->assertStringContainsString('stays on plan vps-nvme-4-mumbai', $e->getMessage(), 'the refusal says the panel and Clouduxe may now disagree');
        $this->assertStringContainsString('next power cycle', $out->adminMessage);
        $m->changePlan(Fixtures::ref(), 'vps-nvme-4-mumbai', []);
        $this->assertCount(1, $api->callsTo('changePlan'), 'the current plan is a no-op');
    }

    public function testReinstallChecksTheImageAndNeverShowsAPassword(): void
    {
        $api = $this->gateway([
            'listImages' => [
                ['object' => 'image', 'id' => 'debian-12', 'name' => 'Debian 12', 'family' => 'linux'],
                ['object' => 'image', 'id' => 'windows-2022', 'name' => 'Windows Server 2022', 'family' => 'windows'],
            ],
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $m = $this->manager($api);
        $this->assertSame(['debian-12' => 'Debian 12'], $m->images(Fixtures::ref()), 'Windows always sets a password, so it is never offered');
        try {
            $m->reinstall(Fixtures::ref(), 'windows-2022', self::KEYS, null, true);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('image_unavailable', $e->errorCode);
        }
        $out = $m->reinstall(Fixtures::ref(), 'debian-12', self::KEYS, null, true);
        $this->assertSame(['imageId' => 'debian-12', 'hostname' => 'node1.acme.example', 'sshKeyIds' => self::KEYS], $api->callsTo('reinstall')[0]['args'][1]);
        $this->assertStringContainsString('no password is set', $out->adminMessage);
        $this->assertStringNotContainsString('will send', $out->customerMessage);
        $this->assertSame([], $api->callsTo('getAction'));
    }

    public function testReinstallWithoutSshKeysIsRefusedBeforeAnyCall(): void
    {
        $api = $this->gateway(['reinstall' => Fixtures::action('reinstall')]);
        try {
            $this->manager($api)->reinstall(Fixtures::ref(), 'debian-12', [], null, true);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_reinstall_off', $e->errorCode);
            $this->assertStringContainsString('SSH key', $e->getMessage());
        }
        $this->assertSame([], $api->calls);
    }

    public function testResetPasswordGoesByEmail(): void
    {
        $api = $this->gateway(['resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $out = $this->manager($api)->resetPassword(Fixtures::ref(), true);
        $this->assertSame([Fixtures::SERVICE_ID, 'cxm1.whmcs.a1b2c3d4.18342.reset-password.g0'], $api->callsTo('resetPasswordByEmail')[0]['args']);
        $this->assertStringContainsString('owner address', $out->adminMessage);
    }

    public function testDetailsUsageAndPending(): void
    {
        $api = $this->gateway(['getUsage' => ['object' => 'usage', 'inboundBytes' => 10, 'outboundBytes' => 20, 'allowanceBytes' => 1000]]);
        $view = $this->manager($api)->details(Fixtures::ref());
        $this->assertSame('203.0.113.10', $view->primaryIpv4());
        $this->assertSame('Active', $view->customerFields()['Status']);
        $this->assertArrayNotHasKey('Clouduxe service id', $view->customerFields());
        $this->assertSame(Fixtures::SERVICE_ID, $view->adminFields()['Clouduxe service id']);
        $this->assertStringNotContainsString('129900', (string) json_encode($view->adminFields()), 'no price is ever shown');
        $this->assertSame(30, $this->manager($api)->usage(Fixtures::ref())->totalBytes());

        $this->store->put(Fixtures::ref(), new LinkState(Fixtures::ORDER_ID));
        $api2 = $this->gateway(['getOrder#seq' => [Fixtures::order('paid', null), Fixtures::order('completed')]]);
        $this->assertSame('Being set up', $this->manager($api2)->details(Fixtures::ref())->statusLabel());
        $this->assertSame('Active', $this->manager($api2)->details(Fixtures::ref())->statusLabel());
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load(Fixtures::ref())->serviceId, 'the order is followed to its service');
    }

    public function testTestConnectionNamesMissingScopes(): void
    {
        $api = new FakeGateway(['currentToken' => ['scopes' => ['services:read', 'orders:read'], 'livemode' => true]]);
        try {
            (new ServiceManager($api, $this->store))->testConnection();
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('services:write', $e->getMessage());
            $this->assertStringContainsString('orders:write', $e->getMessage());
        }
        $ok = new FakeGateway(['currentToken' => ['scopes' => ServiceManager::REQUIRED_SCOPES, 'livemode' => false]]);
        $this->assertStringContainsString('sandbox', (new ServiceManager($ok, $this->store))->testConnection()->adminMessage);
    }
}
