<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec\Tests;

use Clouduxe\BillingModules\Clientexec\Provisioner;
use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private const INSTALL = 'abc123def456';
    private const PACKAGE = 345;
    private const CUSTOMER = 12;
    private const ADDRESS = 'https://billing.example.com/';

    /** The package's plugin settings, as $args['package']['variables'] holds them. */
    private const VARS = [
        'plan' => 'vps-nvme-4-mumbai',
        'image' => 'ubuntu-24.04',
        'cycle' => '1',
        'hostname_domain' => 'servers.example.net',
        'proxy_profile' => '',
        'proxy_ports' => '',
        'customer_rebuild' => '0',
        'ssh_key_ids' => '',
    ];

    private const KEYS = ['5b1f3c2e-8a4d-4e6f-9b0c-1d2e3f4a5b6c'];
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const SESSION = 'sess-7f3a9c';

    private FakePanel $panel;
    private MemoryLinkStore $store;
    private float $now = 1000.0;
    private string $address = self::ADDRESS;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        $this->store = new MemoryLinkStore();
    }

    /** The plugin's own wiring: the address guard over the panel, a fake clock and sleep. */
    private function provisioner(FakeGateway $api): Provisioner
    {
        $guard = Provisioner::writeGuard($this->panel, fn (): string => $this->address);
        $manager = new ServiceManager($api, $this->store, $guard, 20, function (int $s): void {
            $this->now += $s;
        }, fn (): float => $this->now);
        return new Provisioner($manager, $this->panel, self::INSTALL);
    }

    private function ref(int $packageId = self::PACKAGE, int $customerId = self::CUSTOMER): PanelRef
    {
        return new PanelRef('clientexec', self::INSTALL, $packageId, $customerId);
    }

    private function linked(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    private function orderApi(): FakeGateway
    {
        return new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'getPlan' => fn (string $id): array => self::plan($id), 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
    }

    /** Plans as Clouduxe answers getPlan: the type comes from the id's first word; "mystery" has none. */
    private static function plan(string $id): array
    {
        $type = explode('-', $id)[0];
        return ['object' => 'plan', 'id' => $id] + (in_array($type, ['vps', 'dedicated', 'proxy'], true) ? ['type' => $type] : []);
    }

    private function token(int $packageId = self::PACKAGE, string $session = self::SESSION): string
    {
        return Provisioner::formToken($packageId, $session, self::SECRET);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ordering

    public function testCreateOrdersWithThePackageIdInTheKeyAndReference(): void
    {
        $api = $this->orderApi();
        $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1.acme.example');
        $this->assertSame('cxm1.clientexec.abc123def456.345.create.g0', $api->keysFor('createOrder')[0]);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame('clientexec:abc123def456:345', $item['reference']);
        $this->assertSame(['panel' => 'clientexec', 'panelInstall' => self::INSTALL, 'panelServiceId' => '345', 'panelClientId' => '12'], $item['metadata']);
        $this->assertSame('vps-nvme-4-mumbai', $item['planId']);
        $this->assertSame(1, $item['billingCycleMonths']);
        $this->assertSame('node1.acme.example', $item['hostname']);
        $this->assertSame('ubuntu-24.04', $item['imageId']);
        $this->assertSame(['billing.example.com'], $this->panel->recorded, 'the first change records the panel address');
    }

    public function testARetriedCreateReusesTheKeyAndALinkedCreateOrdersNothing(): void
    {
        $api = new FakeGateway([
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'getPlan' => fn (string $id): array => self::plan($id),
            'createOrder#seq' => [FakeGateway::fail('createOrder', ApiFailure::CONNECTION, null), Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())],
            'getService' => Fixtures::service([], $this->ref()),
        ]);
        $p = $this->provisioner($api);
        try {
            $p->create(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1.acme.example');
            $this->fail('the lost answer must fail the create');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::UNKNOWN, $e->retry);
        }
        $p->create(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1.acme.example');
        $keys = $api->keysFor('createOrder');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1], 'the retry sends the same key, so Clouduxe answers the first order');

        // Now linked: a third Create (an admin clicking it again) orders nothing.
        $out = $p->create(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1.acme.example');
        $this->assertCount(2, $api->callsTo('createOrder'));
        $this->assertStringContainsString('Nothing was ordered', $out->adminMessage);
    }

    public function testACreateFoundByReferenceIsAdoptedNotOrderedAgain(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [Fixtures::service([], $this->ref())], 'listOrdersByReference' => []]);
        $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1.acme.example');
        $this->assertSame([], $api->callsTo('createOrder'));
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load($this->ref())->serviceId);
    }

    public function testEveryCallWithoutAPackageOrCustomerIdIsRefusedBeforeAnyCall(): void
    {
        foreach ([[0, self::CUSTOMER], [self::PACKAGE, 0], [-1, -1]] as [$package, $customer]) {
            $api = new FakeGateway();
            $p = $this->provisioner($api);
            foreach ([
                fn () => $p->create($package, $customer, self::VARS, 'node1.acme.example'),
                fn () => $p->suspend($package, $customer),
                fn () => $p->unsuspend($package, $customer),
                fn () => $p->delete($package, $customer),
                fn () => $p->update($package, $customer, self::VARS, ['package' => 1]),
                fn () => $p->adminAction($package, $customer, self::VARS, 'Restart'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('expected a refusal');
                } catch (ModuleException $e) {
                    $this->assertSame('package_id_missing', $e->errorCode);
                }
            }
            $this->assertSame([], $api->calls);
        }
    }

    public function testTheCycleIsTheFixedSettingAndMatchIsRefused(): void
    {
        $this->assertSame(12, Provisioner::cycle(['cycle' => '12']));
        foreach (['', '0', 'match', '2', 'weekly'] as $setting) {
            try {
                Provisioner::cycle(['cycle' => $setting]);
                $this->fail('expected a refusal for ' . $setting);
            } catch (ModuleException $e) {
                $this->assertSame('cycle_unavailable', $e->errorCode);
            }
        }
    }

    public function testAnEmptyPlanOrTheDropdownPlaceholderIsRefusedBeforeAnyOrder(): void
    {
        foreach (['', '0'] as $plan) {
            $api = $this->orderApi();
            try {
                $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, ['plan' => $plan] + self::VARS, 'node1.acme.example');
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('cx_plan_missing', $e->errorCode);
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
    }

    public function testThePlanMustBeOfTheKindThePackageIsSetUpAs(): void
    {
        foreach ([
            'a proxy plan on a server package' => [['plan' => 'proxy-game'] + self::VARS, 'proxy'],
            'an unknown plan on a server package' => [['plan' => 'mystery'] + self::VARS, 'unknown'],
            'a server plan on a proxy package' => [['plan' => 'vps-nvme-4-mumbai'] + self::PROXY_VARS, 'vps'],
        ] as $case => [$vars, $type]) {
            $api = $this->proxySetup();
            try {
                $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, $vars, 'node1.acme.example', '203.0.113.10', '27015');
                $this->fail('expected a refusal: ' . $case);
            } catch (ModuleException $e) {
                $this->assertSame('cx_plan_type_mismatch', $e->errorCode, $case);
                $this->assertStringContainsString($type, $e->getMessage());
            }
            $this->assertSame([], $api->callsTo('createOrder'), $case);
        }
        // And the matching kinds are ordered.
        foreach ([['plan' => 'dedicated-epyc-64'] + self::VARS, self::PROXY_VARS] as $vars) {
            $this->setUp();
            $api = $this->proxySetup();
            $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, $vars, 'node1.acme.example', '203.0.113.10', '27015');
            $this->assertCount(1, $api->callsTo('createOrder'));
        }
    }

    public function testASingleLabelDomainFallsBackToTheHostnameDomain(): void
    {
        $spec = $this->provisioner($this->orderApi())->spec(self::PACKAGE, self::CUSTOMER, self::VARS, 'node1');
        $this->assertSame('srv345.servers.example.net', $spec->hostname);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Proxy origin: both directions

    private const OWN_VPS = '11111111-1111-4111-8111-111111111111';
    private const OTHER_VPS = '22222222-2222-4222-8222-222222222222';

    private const PROXY_VARS = ['plan' => 'proxy-game', 'image' => '', 'proxy_profile' => 'game', 'proxy_ports' => 'udp:27015-27030'] + self::VARS;

    /** Customer 12 owns package 500 (203.0.113.10); customer 88 owns package 600 (198.51.100.99). */
    private function proxySetup(): FakeGateway
    {
        $own = $this->ref(500, 12);
        $other = $this->ref(600, 88);
        $this->store->put($own, new LinkState(null, self::OWN_VPS));
        $this->store->put($other, new LinkState(null, self::OTHER_VPS));
        $this->panel->activePackages = [12 => [500, self::PACKAGE], 88 => [600]];
        $services = [
            self::OWN_VPS => Fixtures::service(['id' => self::OWN_VPS, 'server' => ['ipv4' => ['203.0.113.10']] + Fixtures::service()['server']], $own),
            self::OTHER_VPS => Fixtures::service(['id' => self::OTHER_VPS, 'server' => ['ipv4' => ['198.51.100.99']] + Fixtures::service()['server']], $other),
        ];
        return new FakeGateway([
            'getService' => fn (string $id): array => $services[$id],
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'getPlan' => fn (string $id): array => self::plan($id),
            'createOrder' => Fixtures::order('paid', null, $this->ref()),
        ]);
    }

    public function testProxyOriginFromTheCustomersOwnServerIsOrdered(): void
    {
        $api = $this->proxySetup();
        $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, self::PROXY_VARS, '', '203.0.113.10', '27015');
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 27015], $item['origin']);
        $this->assertSame('game', $item['profile']);
        $this->assertArrayNotHasKey('hostname', $item);
        $this->assertArrayNotHasKey('imageId', $item);
        $this->assertSame([['customer' => 12, 'exclude' => self::PACKAGE, 'activeOnly' => true]], $this->panel->packageQueries, 'a new order counts only the customer\'s active packages');
        $this->assertSame('203.0.113.10', $this->store->load($this->ref())->originIp);
    }

    public function testProxyOriginFromAnotherCustomersServerIsRefusedAndNeverRead(): void
    {
        $api = $this->proxySetup();
        try {
            $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, self::PROXY_VARS, '', '198.51.100.99', '27015');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
            $this->assertStringNotContainsString('198.51.100.99', $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('createOrder'));
        $read = array_map(static fn (array $c): string => $c['args'][0], $api->callsTo('getService'));
        $this->assertNotContains(self::OTHER_VPS, $read, 'another customer\'s service is never even read');
    }

    public function testProxyOriginOutsideTheAccountOrWithoutAPortIsRefused(): void
    {
        $api = $this->proxySetup();
        foreach ([['8.8.8.8', '27015', 'origin_not_yours'], ['203.0.113.10', '', 'origin_invalid'], ['not-an-ip', '27015', 'origin_invalid'], ['', '', 'origin_invalid']] as [$ip, $port, $code]) {
            try {
                $this->provisioner($api)->create(self::PACKAGE, self::CUSTOMER, self::PROXY_VARS, '', $ip, $port);
                $this->fail('expected a refusal for ' . $ip . ':' . $port);
            } catch (ModuleException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    public function testSuspendMarksThenPowersOffAndWaitsForThePowerOff(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('power_off'),
            'getAction#seq' => [Fixtures::action('power_off', 'running'), Fixtures::action('power_off', 'succeeded')],
        ]);
        $this->provisioner($api)->suspend(self::PACKAGE, self::CUSTOMER);
        $this->assertSame(['metadata' => ['panelSuspended' => '1']], $api->callsTo('updateService')[0]['args'][1]);
        $this->assertTrue($this->store->load($this->ref())->panelSuspended);
        $this->assertSame('poweroff', $api->callsTo('power')[0]['args'][1]);
        $this->assertCount(2, $api->callsTo('getAction'));
    }

    public function testASuspendWhosePowerOffFailsIsReportedAsFailed(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('power_off'),
            'getAction' => Fixtures::action('power_off', 'failed'),
        ]);
        try {
            $this->provisioner($api)->suspend(self::PACKAGE, self::CUSTOMER);
            $this->fail('a failed power-off must fail the suspend');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_failed', $e->errorCode);
        }
    }

    public function testDeleteWithoutALinkAdoptsByReferenceThenTerminates(): void
    {
        $api = new FakeGateway([
            'listServicesByReference' => [Fixtures::service([], $this->ref())],
            'listOrdersByReference' => [],
            'getService' => Fixtures::service([], $this->ref()),
            'terminate' => Fixtures::action('terminate'),
        ]);
        $this->provisioner($api)->delete(self::PACKAGE, self::CUSTOMER);
        $this->assertSame('cxm1.clientexec.abc123def456.345.terminate.g0', $api->keysFor('terminate')[0]);
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load($this->ref())->serviceId);
    }

    public function testDeleteOfAServiceAlreadyEndedOnClouduxeSucceeds(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'terminate' => FakeGateway::fail('terminate', 'service_ended', 409, 'conflict_error'),
        ]);
        $out = $this->provisioner($api)->delete(self::PACKAGE, self::CUSTOMER);
        $this->assertStringContainsString('Already ended', $out->adminMessage);
    }

    public function testDeleteWithNothingOnClouduxeSaysSo(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => []]);
        $out = $this->provisioner($api)->delete(self::PACKAGE, self::CUSTOMER);
        $this->assertStringContainsString('Nothing to terminate', $out->adminMessage);
        $this->assertSame([], $api->callsTo('terminate'));
    }

    private function planApi(): FakeGateway
    {
        return new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
            'getAction' => Fixtures::action('plan_change', 'running'),
        ]);
    }

    public function testAPackageChangeChangesThePlanOnceAndSkipsTheSamePlan(): void
    {
        $this->linked();
        $api = $this->planApi();
        $p = $this->provisioner($api);
        $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS, ['package' => 1]);
        $this->assertSame('vps-nvme-8-mumbai', $api->callsTo('changePlan')[0]['args'][1]);
        $out = $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS, ['package' => 1]);
        $this->assertCount(1, $api->callsTo('changePlan'), 'a plan change already waiting is not sent again');
        $this->assertStringContainsString('Nothing new was sent', (string) $out?->adminMessage);
        $out = $p->update(self::PACKAGE, self::CUSTOMER, self::VARS, ['package' => 1]);
        $this->assertCount(1, $api->callsTo('changePlan'), 'the service is still on vps-nvme-4-mumbai');
        $this->assertStringContainsString('nothing was changed', (string) $out?->adminMessage, 'a package change that changes nothing says so plainly');
        $this->assertStringContainsString('check the new package\'s Plan setting', (string) $out?->adminMessage);
    }

    public function testAPackageChangeWhoseNameOnServerDisagreesIsRefusedAndOneThatAgreesRuns(): void
    {
        $this->linked();
        $api = $this->planApi();
        $p = $this->provisioner($api);
        try {
            // Clientexec names the new plan in name_on_server, but the variables still hold the old package's plan.
            $p->update(self::PACKAGE, self::CUSTOMER, self::VARS, ['package' => 1], 'vps-nvme-8-mumbai');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_plan_mismatch', $e->errorCode);
            $this->assertStringContainsString('vps-nvme-8-mumbai', $e->getMessage());
            $this->assertStringNotContainsString('Already on', $e->getMessage());
        }
        $this->assertSame([], $api->calls, 'refused before anything is read or sent');
        $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS, ['package' => 1], 'vps-nvme-8-mumbai');
        $this->assertCount(1, $api->callsTo('changePlan'), 'when the two agree, the change runs');
        $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS, ['package' => 1], '');
        $this->assertCount(1, $api->callsTo('changePlan'), 'an empty name_on_server leaves the Plan setting in charge');
    }

    public function testAPasswordChangeInTheSameUpdateSaysThePlanPartRanAndNamesNoSupplier(): void
    {
        $this->linked();
        $api = $this->planApi();
        try {
            $this->provisioner($api)->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS, ['package' => 1, 'password' => 'hunter2-new']);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_password_not_sent', $e->errorCode);
            $this->assertStringContainsString('package change in this update was handled', $e->getMessage());
            foreach ([$e->getMessage(), $e->customerMessage] as $text) {
                $this->assertStringNotContainsString('Clouduxe', $text);
                $this->assertStringNotContainsString('hunter2', $text);
            }
        }
        $this->assertCount(1, $api->callsTo('changePlan'));
    }

    public function testADowngradeIsRefusedWithMoveItBack(): void
    {
        $this->linked();
        $api = $this->planApi();
        try {
            $this->provisioner($api)->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'vps-nvme-2-mumbai'] + self::VARS, ['package' => 1]);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('plan_change_not_allowed', $e->errorCode);
            $this->assertStringContainsString('move it back', $e->getMessage());
        }
        $this->assertSame([], $api->callsTo('changePlan'));
    }

    public function testAPasswordChangeIsNeverSentAndOtherChangesSendNothing(): void
    {
        $this->linked();
        $api = $this->planApi();
        $p = $this->provisioner($api);
        $this->assertNull($p->update(self::PACKAGE, self::CUSTOMER, self::VARS, ['domain' => 'new.example.com', 'ip' => '203.0.113.99']));
        try {
            $p->update(self::PACKAGE, self::CUSTOMER, self::VARS, ['password' => 'hunter2-new']);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_password_not_sent', $e->errorCode);
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
            $this->assertStringNotContainsString('Clouduxe', $e->getMessage(), 'a password change may be seen by anyone: it names no supplier');
            $this->assertStringNotContainsString('Clouduxe', $e->customerMessage);
            $this->assertStringNotContainsString('package change', $e->getMessage(), 'no package change ran');
        }
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $this->assertSame([], $api->callsTo('changePlan'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A proxy's origin, checked again on unsuspend and plan change

    /** A suspended proxy (package 345, customer 12) that forwards to 203.0.113.10, customer 12's VPS (package 500). */
    private function existingProxy(string $vpsIp, string $vpsStatus = 'active'): FakeGateway
    {
        $proxyRef = $this->ref();
        $vpsRef = $this->ref(500, 12);
        $this->store->put($proxyRef, new LinkState(null, 'p-1', null, true, [], null, null, '203.0.113.10', 27015));
        $this->store->put($vpsRef, new LinkState(null, self::OWN_VPS));
        $this->panel->otherPackages = [12 => [500]];
        $proxy = Fixtures::service(['id' => 'p-1', 'type' => 'proxy', 'server' => null, 'planId' => 'proxy-1', 'metadata' => $proxyRef->metadata() + ['panelSuspended' => '1']], $proxyRef);
        $vps = Fixtures::service(['id' => self::OWN_VPS, 'status' => $vpsStatus, 'server' => ['ipv4' => [$vpsIp]] + Fixtures::service()['server']], $vpsRef);
        return new FakeGateway([
            'getService' => fn (string $id): array => $id === 'p-1' ? $proxy : $vps,
            'updateService' => $proxy,
            'listPlanOptions' => [['planId' => 'proxy-2']],
            'changePlan' => Fixtures::action('plan_change'),
            'getAction' => Fixtures::action('plan_change', 'running'),
        ]);
    }

    public function testUnsuspendAndPlanChangeOfAProxyWhoseOriginLeftTheCustomerAreRefused(): void
    {
        $api = $this->existingProxy('198.51.100.7');
        $p = $this->provisioner($api);
        foreach ([
            fn () => $p->unsuspend(self::PACKAGE, self::CUSTOMER),
            fn () => $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'proxy-2'] + self::PROXY_VARS, ['package' => 1]),
        ] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('origin_not_yours', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $api->callsTo('changePlan'));
    }

    public function testUnsuspendAndPlanChangeOfAProxyWhoseOriginIsStillTheCustomersRun(): void
    {
        // The VPS is suspended in Clientexec and on Clouduxe: it is still the customer's own, so the proxy may come back.
        $api = $this->existingProxy('203.0.113.10', 'suspended');
        $p = $this->provisioner($api);
        $p->unsuspend(self::PACKAGE, self::CUSTOMER);
        $this->assertCount(1, $api->callsTo('updateService'));
        $p->update(self::PACKAGE, self::CUSTOMER, ['plan' => 'proxy-2'] + self::PROXY_VARS, ['package' => 1]);
        $this->assertCount(1, $api->callsTo('changePlan'));
        $asked = array_filter($this->panel->packageQueries, static fn (array $q): bool => $q['customer'] === self::CUSTOMER && $q['exclude'] === self::PACKAGE && !$q['activeOnly']);
        $this->assertCount(2, $asked, 'unsuspend and the package change each asked for all of the customer\'s packages');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Customer actions: the owner check and the form token, both directions

    public function testACustomerActionWithThisSessionsTokenRuns(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('restart')]);
        $out = $this->provisioner($api)->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, self::VARS, [FormToken::FIELD => $this->token(), 'cx_action' => 'restart'], self::SESSION, self::SECRET);
        $this->assertSame('restart', $api->callsTo('power')[0]['args'][1]);
        $this->assertNotSame('', $out->customerMessage);
    }

    public function testACustomerActionWithoutTheRightTokenIsRefusedBeforeAnyCall(): void
    {
        $this->linked();
        foreach ([
            'missing' => [[], self::SESSION],
            'empty' => [[FormToken::FIELD => ''], self::SESSION],
            'wrong' => [[FormToken::FIELD => str_repeat('a', 64)], self::SESSION],
            'not a string' => [[FormToken::FIELD => ['x']], self::SESSION],
            'another package' => [[FormToken::FIELD => $this->token(346)], self::SESSION],
            'another session' => [[FormToken::FIELD => $this->token(self::PACKAGE, 'sess-other')], self::SESSION],
            'no session' => [[FormToken::FIELD => $this->token()], ''],
        ] as $case => [$form, $session]) {
            $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('restart')]);
            try {
                $this->provisioner($api)->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, self::VARS, $form + ['cx_action' => 'restart'], $session, self::SECRET);
                $this->fail('expected a refusal: ' . $case);
            } catch (ModuleException $e) {
                $this->assertSame('cx_form_token', $e->errorCode, $case);
                $this->assertSame(Provisioner::FORM_EXPIRED, $e->customerMessage);
            }
            $this->assertSame([], $api->calls, $case);
        }
    }

    public function testACustomerActionOnAnotherCustomersPackageIsRefusedBeforeAnyCall(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('restart')]);
        foreach ([[self::CUSTOMER, 88], [0, 0], [self::CUSTOMER, 0]] as [$owner, $viewer]) {
            try {
                $this->provisioner($api)->customerAction(self::PACKAGE, $owner, $viewer, self::VARS, [FormToken::FIELD => $this->token(), 'cx_action' => 'restart'], self::SESSION, self::SECRET);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('not_yours', $e->errorCode);
                $this->assertSame(Provisioner::NOT_YOURS, $e->customerMessage);
            }
        }
        $this->assertSame([], $api->calls);
    }

    public function testCustomerResetAndReinstallAreOffUnlessThePackageAllowsThem(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $p = $this->provisioner($api);
        $form = [FormToken::FIELD => $this->token(), 'cx_action' => 'reset_password'];
        try {
            $p->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, self::VARS, $form, self::SESSION, self::SECRET);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('not available', $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $p->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, ['customer_rebuild' => '1'] + self::VARS, $form, self::SESSION, self::SECRET);
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
    }

    public function testUnknownCustomerActionsAreRefusedWithoutACall(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref())]);
        foreach (['terminate', 'Restart', '', 'delete'] as $action) {
            try {
                $this->provisioner($api)->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, ['customer_rebuild' => '1'] + self::VARS, [FormToken::FIELD => $this->token(), 'cx_action' => $action], self::SESSION, self::SECRET);
                $this->fail('expected a refusal for ' . $action);
            } catch (ModuleException $e) {
                $this->assertStringContainsString('not available', $e->customerMessage);
            }
        }
        $this->assertSame([], $api->calls);
    }

    private const IMAGES = [
        ['object' => 'image', 'id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux'],
        ['object' => 'image', 'id' => 'windows-2022', 'name' => 'Windows Server 2022', 'family' => 'windows'],
    ];

    public function testCustomerReinstallTakesOnlyALinuxImageOfThisServerAndSendsTheKeys(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'listImages' => self::IMAGES, 'reinstall' => Fixtures::action('reinstall')]);
        $vars = ['customer_rebuild' => '1', 'ssh_key_ids' => self::KEYS[0]] + self::VARS;
        foreach (['some-other-image', 'windows-2022'] as $image) {
            try {
                $this->provisioner($api)->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, $vars, [FormToken::FIELD => $this->token(), 'cx_action' => 'reinstall', 'cx_image' => $image], self::SESSION, self::SECRET);
                $this->fail('expected a refusal for ' . $image);
            } catch (ModuleException) {
                $this->assertSame([], $api->callsTo('reinstall'));
            }
        }
        $this->provisioner($api)->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, $vars, [FormToken::FIELD => $this->token(), 'cx_action' => 'reinstall', 'cx_image' => 'ubuntu-24.04'], self::SESSION, self::SECRET);
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'sshKeyIds' => self::KEYS], array_intersect_key($api->callsTo('reinstall')[0]['args'][1], ['imageId' => 1, 'sshKeyIds' => 1]));
    }

    public function testReinstallIsRefusedWithoutSshKeys(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'listImages' => self::IMAGES, 'reinstall' => Fixtures::action('reinstall')]);
        $p = $this->provisioner($api);
        $vars = ['customer_rebuild' => '1'] + self::VARS;
        foreach ([
            fn () => $p->adminAction(self::PACKAGE, self::CUSTOMER, $vars, 'Reinstall'),
            fn () => $p->customerAction(self::PACKAGE, self::CUSTOMER, self::CUSTOMER, $vars, [FormToken::FIELD => $this->token(), 'cx_action' => 'reinstall', 'cx_image' => 'ubuntu-24.04'], self::SESSION, self::SECRET),
        ] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('cx_reinstall_off', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('reinstall'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Admin actions

    public function testAdminActionsMapToTheirCoreActions(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('restart'),
            'listImages' => self::IMAGES,
            'reinstall' => Fixtures::action('reinstall'),
            'resetPasswordByEmail' => Fixtures::action('reset_password'),
        ]);
        $p = $this->provisioner($api);
        foreach (Provisioner::POWER as $action => $core) {
            $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, $action);
            $this->assertSame($core, end($api->calls)['args'][1]);
        }
        $p->adminAction(self::PACKAGE, self::CUSTOMER, ['ssh_key_ids' => self::KEYS[0]] + self::VARS, 'Reinstall');
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'hostname' => 'node1.acme.example', 'sshKeyIds' => self::KEYS], $api->callsTo('reinstall')[0]['args'][1]);
        $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'ResetPassword');
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
        try {
            $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'Terminate');
            $this->fail('expected a refusal');
        } catch (ModuleException) {
            $this->assertSame([], $api->callsTo('terminate'));
        }
    }

    public function testAvailableActionsFollowTheStateOnClouduxe(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => []]);
        $this->assertSame(['Create'], $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS));

        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref())]);
        $this->assertSame(['Suspend', 'Boot', 'Restart', 'Shutdown', 'PowerOff', 'ResetPassword', 'Delete'], $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS));
        $this->assertContains('Reinstall', $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, ['ssh_key_ids' => self::KEYS[0]] + self::VARS, self::ADDRESS));

        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID, null, true));
        $api = new FakeGateway(['getService' => Fixtures::service(['metadata' => $this->ref()->metadata() + ['panelSuspended' => '1']], $this->ref())]);
        $this->assertSame(['UnSuspend', 'Suspend', 'PowerOff', 'Delete'], $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS), 'marked suspended but still running: Suspend and PowerOff stay');

        $stopped = Fixtures::service(['metadata' => $this->ref()->metadata() + ['panelSuspended' => '1'], 'server' => ['powerState' => 'stopped'] + Fixtures::service()['server']], $this->ref());
        $api = new FakeGateway(['getService' => $stopped]);
        $this->assertSame(['UnSuspend', 'Delete'], $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS), 'confirmed stopped: only UnSuspend and Delete');
    }

    public function testAfterAFailedSuspendTheAdminCanStillSuspendAndPowerOff(): void
    {
        $this->linked();
        $running = Fixtures::service([], $this->ref());
        $marked = Fixtures::service(['metadata' => $this->ref()->metadata() + ['panelSuspended' => '1']], $this->ref());
        $api = new FakeGateway([
            'getService#seq' => [$running, $marked, $marked, $marked, $marked],
            'updateService' => $marked,
            'power' => fn (string $id, string $action): array => Fixtures::action($action),
            'getAction#seq' => [Fixtures::action('power_off', 'failed'), Fixtures::action('power_off', 'succeeded')],
        ]);
        $p = $this->provisioner($api);
        try {
            $p->suspend(self::PACKAGE, self::CUSTOMER);
            $this->fail('the failed power-off must fail the suspend');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_failed', $e->errorCode);
        }
        $actions = $p->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS);
        $this->assertContains('Suspend', $actions);
        $this->assertContains('PowerOff', $actions);
        $this->assertContains('UnSuspend', $actions);

        // The admin runs Suspend again: it powers off and succeeds.
        $p->suspend(self::PACKAGE, self::CUSTOMER);
        $this->assertCount(2, $api->callsTo('power'));
        $this->assertCount(1, $api->callsTo('updateService'), 'the mark is not written twice');
        $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'PowerOff');
        $this->assertSame('poweroff', end($api->calls)['args'][1], 'the admin\'s PowerOff runs while marked suspended');
    }

    public function testAMarkedServerStillBeingBuiltOffersSuspendButNotPowerOff(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID, null, true));
        $api = new FakeGateway(['getService' => Fixtures::service(['status' => 'provisioning', 'metadata' => $this->ref()->metadata() + ['panelSuspended' => '1']], $this->ref())]);
        $this->assertSame(['UnSuspend', 'Suspend', 'Delete'], $this->provisioner($api)->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, self::ADDRESS));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A copy of the panel: both directions

    public function testChangesRunAtTheRecordedAddressAndPauseAtAnotherUntilConfirmed(): void
    {
        $this->linked();
        $this->panel->address = 'billing.example.com';
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('restart'), 'terminate' => Fixtures::action('terminate')]);

        // Same address (scheme, www and trailing slash aside): runs.
        $this->address = 'http://www.billing.example.com';
        $this->provisioner($api)->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'Restart');
        $this->assertCount(1, $api->callsTo('power'));

        // Another address, as a staging copy runs at: every change pauses, reading still works.
        $this->address = 'https://staging.example.com';
        $p = $this->provisioner($api);
        foreach ([fn () => $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'Restart'), fn () => $p->delete(self::PACKAGE, self::CUSTOMER)] as $call) {
            try {
                $call();
                $this->fail('expected a pause');
            } catch (ModuleException $e) {
                $this->assertSame('cx_panel_moved', $e->errorCode);
                $this->assertStringContainsString('ConfirmMoved', $e->getMessage());
            }
        }
        $this->assertCount(1, $api->callsTo('power'));
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertSame('billing.example.com', $this->panel->address, 'a paused change records nothing');
        $this->assertNotNull($p->view(self::PACKAGE, self::CUSTOMER, self::VARS, false, false)['ready']);
        $this->assertContains('ConfirmMoved', $p->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, $this->address));

        // The admin confirms the move: the new address is recorded and changes run again.
        $out = $p->confirmMoved($this->address);
        $this->assertStringContainsString('staging.example.com', $out->adminMessage);
        $this->assertSame('staging.example.com', $this->panel->address);
        $p->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'Restart');
        $this->assertCount(2, $api->callsTo('power'));
        $this->assertNotContains('ConfirmMoved', $p->availableActions(self::PACKAGE, self::CUSTOMER, self::VARS, $this->address));
    }

    public function testConfirmMovedNeedsAnAddress(): void
    {
        $this->expectException(ModuleException::class);
        $this->provisioner(new FakeGateway())->confirmMoved('  ');
    }

    public function testAnEmptyAddressPausesEveryChangeAndRecordsNothing(): void
    {
        $this->linked();
        $this->address = '';
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('restart')]);
        try {
            $this->provisioner($api)->adminAction(self::PACKAGE, self::CUSTOMER, self::VARS, 'Restart');
            $this->fail('expected a pause');
        } catch (ModuleException $e) {
            $this->assertSame('cx_panel_moved', $e->errorCode);
            $this->assertStringContainsString('Clientexec URL', $e->getMessage());
        }
        $this->assertSame([], $api->callsTo('power'));
        $this->assertSame([], $this->panel->recorded);
        $this->assertSame('', Provisioner::address('  ', 'web1:/srv/ce'), 'no URL setting: no address');
    }

    public function testTheAddressJoinsTheUrlSettingAndWhereThePluginRuns(): void
    {
        $here = Provisioner::address('https://www.Billing.example.com/', 'web1:/srv/ce/plugins/server/clouduxe');
        $this->assertSame('billing.example.com on web1:/srv/ce/plugins/server/clouduxe', $here);
        // A database copy carries the URL setting, but not the machine or folder it runs in.
        $this->assertNotSame(PanelAddress::normalize($here), PanelAddress::normalize(Provisioner::address('https://billing.example.com', 'staging:/srv/ce/plugins/server/clouduxe')));
        $this->assertNotSame(PanelAddress::normalize($here), PanelAddress::normalize(Provisioner::address('https://billing.example.com', 'web1:/srv/ce-copy/plugins/server/clouduxe')));
        $this->assertSame('', Provisioner::address('https://billing.example.com', ''), 'no host name: no address, so changes pause');
        $this->assertSame('', Provisioner::address('', 'web1:/srv/ce/plugins/server/clouduxe'), 'no URL setting: no address');

        // So a copy whose URL setting was not changed still pauses.
        $this->linked();
        $this->panel->address = PanelAddress::normalize($here);
        $this->address = Provisioner::address('https://billing.example.com', 'staging:/srv/ce/plugins/server/clouduxe');
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'terminate' => Fixtures::action('terminate')]);
        try {
            $this->provisioner($api)->delete(self::PACKAGE, self::CUSTOMER);
            $this->fail('expected a pause');
        } catch (ModuleException $e) {
            $this->assertSame('cx_panel_moved', $e->errorCode);
        }
        $this->assertSame([], $api->callsTo('terminate'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Views and logs

    public function testNeitherViewShowsClouduxeIds(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'getUsage' => ['inboundBytes' => 1073741824, 'outboundBytes' => 0, 'allowanceBytes' => null, 'periodEnd' => '2026-12-31']]);
        $p = $this->provisioner($api);
        $customer = $p->view(self::PACKAGE, self::CUSTOMER, self::VARS, true);
        $this->assertTrue($customer['ready']);
        $this->assertTrue($customer['canPower']);
        $this->assertFalse($customer['canReinstall']);
        $this->assertFalse($customer['canResetPassword']);
        $this->assertArrayNotHasKey('Clouduxe service id', $customer['fields']);
        $this->assertSame('1.0 GB', $customer['usage']['used']);
        $admin = $p->view(self::PACKAGE, self::CUSTOMER, self::VARS, false);
        // The admin tab is open to any staff member who can see the client: it shows what the customer sees, plus
        // the reinstall note, and no Clouduxe ids or billing dates.
        $this->assertArrayNotHasKey('Clouduxe service id', $admin['fields']);
        $this->assertNotContains(Fixtures::SERVICE_ID, $admin['fields']);
        $this->assertSame('203.0.113.10', explode(',', $admin['fields']['IPv4'])[0]);
        $this->assertArrayHasKey('Reinstall', $admin['fields']);
    }

    public function testAViewNeverThrowsAndShowsTheCustomerOnlySafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => FakeGateway::fail('getService', 'token_revoked', 401, 'authentication_error')]);
        $view = $this->provisioner($api)->view(self::PACKAGE, self::CUSTOMER, self::VARS, true);
        $this->assertFalse($view['ready']);
        $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $view['message']);
        $this->assertFalse($this->panel->logs[0]['success']);
    }

    public function testTheApiTokenNeverReachesTheLog(): void
    {
        $this->provisioner(new FakeGateway())->log('create', self::PACKAGE, 'failed with cxk_live_abcdef123', false);
        $this->assertSame(self::PACKAGE, $this->panel->logs[0]['package']);
        $this->assertStringNotContainsString('abcdef123', $this->panel->logs[0]['message']);
    }
}
