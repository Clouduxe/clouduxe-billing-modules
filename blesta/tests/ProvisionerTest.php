<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Blesta\Tests;

use Clouduxe\BillingModules\Blesta\Provisioner;
use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private const INSTALL = 'abc123def456';
    private const SERVICE = 4210;
    private const CLIENT = 77;

    private const META = [
        'plan' => 'vps-nvme-4-mumbai',
        'image' => 'ubuntu-24.04',
        'cycle' => 'match',
        'hostname_domain' => 'servers.example.net',
        'proxy_profile' => '',
        'proxy_ports' => '',
        'customer_rebuild' => 'false',
    ];

    /** The package's pricing rows, as Blesta keeps them: a term and a period. */
    private const PRICING = [
        ['id' => 11, 'term' => 1, 'period' => 'month'],
        ['id' => 12, 'term' => 1, 'period' => 'year'],
        ['id' => 13, 'term' => 2, 'period' => 'month'],
        ['id' => 14, 'term' => 1, 'period' => 'onetime'],
    ];

    private const KEYS = ['5b1f3c2e-8a4d-4e6f-9b0c-1d2e3f4a5b6c'];

    private FakePanel $panel;
    private MemoryLinkStore $store;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        $this->store = new MemoryLinkStore();
    }

    /** A fake clock and sleep, so a wait for an action costs no real time. */
    private function provisioner(FakeGateway $api): Provisioner
    {
        $manager = new ServiceManager($api, $this->store, null, 20, function (int $s): void {
            $this->now += $s;
        }, fn (): float => $this->now);
        return new Provisioner($manager, $this->panel, self::INSTALL);
    }

    /** addService's $vars when Blesta activates a paid pending service: its stored fields plus what Blesta adds. */
    private function vars(array $over = []): array
    {
        return array_replace([
            'service_id' => self::SERVICE,
            'client_id' => self::CLIENT,
            'pricing_id' => 11,
            'status' => 'active',
            'use_module' => 'true',
            'configoptions' => [],
            Provisioner::FIELD_HOSTNAME => 'node1.acme.example',
        ], $over);
    }

    private function ref(int $serviceId = self::SERVICE, int $clientId = self::CLIENT): PanelRef
    {
        return new PanelRef('blesta', self::INSTALL, $serviceId, $clientId);
    }

    private function linked(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    private function orderApi(): FakeGateway
    {
        return new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ordering

    public function testCreateOrdersWithTheBlestaServiceIdInTheKeyAndReference(): void
    {
        $api = $this->orderApi();
        $this->provisioner($api)->create($this->vars(), self::META, self::PRICING);
        $this->assertSame('cxm1.blesta.abc123def456.4210.create.g0', $api->keysFor('createOrder')[0]);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame('blesta:abc123def456:4210', $item['reference']);
        $this->assertSame(['panel' => 'blesta', 'panelInstall' => self::INSTALL, 'panelServiceId' => '4210', 'panelClientId' => '77'], $item['metadata']);
        $this->assertSame('vps-nvme-4-mumbai', $item['planId']);
        $this->assertSame(1, $item['billingCycleMonths']);
        $this->assertSame('node1.acme.example', $item['hostname']);
        $this->assertSame('ubuntu-24.04', $item['imageId']);
    }

    public function testARetriedActivationReusesTheKeyAndNeverOrdersTwice(): void
    {
        $api = new FakeGateway([
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'createOrder#seq' => [FakeGateway::fail('createOrder', ApiFailure::CONNECTION, null), Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())],
        ]);
        $p = $this->provisioner($api);
        try {
            $p->create($this->vars(), self::META, self::PRICING);
            $this->fail('the lost answer must fail the activation');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::UNKNOWN, $e->retry);
        }
        $p->create($this->vars(), self::META, self::PRICING);
        $keys = $api->keysFor('createOrder');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1], 'the retry sends the same key, so Clouduxe answers the first order');
    }

    public function testAnActiveServiceAddedWithoutAnIdIsRefusedBeforeAnyCall(): void
    {
        $api = new FakeGateway();
        try {
            $this->provisioner($api)->create($this->vars(['service_id' => null]), self::META, self::PRICING);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('service_id_missing', $e->errorCode);
            $this->assertStringContainsString('Pending', $e->getMessage());
        }
        $this->assertSame([], $api->calls);
    }

    public function testCycleFollowsTheTermAndPeriod(): void
    {
        $this->assertSame(1, Provisioner::cycle(self::META, self::PRICING, 11));
        $this->assertSame(12, Provisioner::cycle(self::META, self::PRICING, '12'));
        $this->assertSame(6, Provisioner::cycle(['cycle' => '6'] + self::META, self::PRICING, 11), 'a fixed setting wins');
        foreach ([13, 14, 99] as $pricingId) {
            try {
                Provisioner::cycle(self::META, self::PRICING, $pricingId);
                $this->fail('expected no match for pricing ' . $pricingId);
            } catch (ModuleException $e) {
                $this->assertSame('cycle_unavailable', $e->errorCode);
            }
        }
    }

    private const ALLOWED = ['allowed_plans' => 'vps-nvme-4-singapore, vps-nvme-8-mumbai', 'allowed_images' => 'debian-12'];
    private const SELECTS = ['plan' => 'select', 'os' => 'radio'];

    public function testSelectOptionsOnTheAllowListOverridePlanAndImage(): void
    {
        $spec = $this->provisioner(new FakeGateway())->spec(self::SERVICE, self::CLIENT, $this->vars([
            'configoptions' => ['plan' => 'vps-nvme-4-singapore', 'os' => 'debian-12'],
            Provisioner::FIELD_HOSTNAME => 'node1',
        ]), self::ALLOWED + self::META, self::PRICING, self::SELECTS);
        $this->assertSame('vps-nvme-4-singapore', $spec->planId);
        $this->assertSame('debian-12', $spec->imageId);
        $this->assertSame('srv4210.servers.example.net', $spec->hostname, 'a single-label name falls back to the hostname domain');

        // The package's own plan and image need no allow-list entry.
        $spec = $this->provisioner(new FakeGateway())->spec(self::SERVICE, self::CLIENT, $this->vars([
            'configoptions' => ['plan' => 'vps-nvme-4-mumbai', 'os' => 'ubuntu-24.04'],
        ]), self::META, self::PRICING, self::SELECTS);
        $this->assertSame('vps-nvme-4-mumbai', $spec->planId);
    }

    public function testAnOptionValueOffTheAllowListIsRefusedBeforeAnyOrder(): void
    {
        foreach ([
            [['plan' => 'dedicated-epyc-64'], 'plan'],
            [['os' => 'windows-2022'], 'operating system'],
        ] as [$options, $what]) {
            $api = $this->orderApi();
            try {
                $this->provisioner($api)->create($this->vars(['configoptions' => $options]), self::ALLOWED + self::META, self::PRICING, self::SELECTS);
                $this->fail('expected a refusal for ' . $what);
            } catch (ModuleException $e) {
                $this->assertSame('cx_option_not_allowed', $e->errorCode);
                $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $e->customerMessage);
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
    }

    public function testAFreeTextOrUntypedPlanOptionIsRefusedBeforeAnyOrder(): void
    {
        foreach ([['plan' => 'text'], ['plan' => 'textarea'], ['plan' => 'quantity'], []] as $types) {
            $api = $this->orderApi();
            try {
                // Even a value that is on the allow-list: a customer typed it, so it is not trusted.
                $this->provisioner($api)->create($this->vars(['configoptions' => ['plan' => 'vps-nvme-8-mumbai']]), self::ALLOWED + self::META, self::PRICING, $types);
                $this->fail('expected a refusal for ' . json_encode($types));
            } catch (ModuleException $e) {
                $this->assertSame('cx_option_free_text', $e->errorCode);
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
    }

    public function testOnlyTheOrderFormFieldsAreKept(): void
    {
        $fields = Provisioner::fields($this->vars(['secret' => 'x', Provisioner::FIELD_ORIGIN_IP => ' 203.0.113.10 ']));
        $this->assertSame(Provisioner::FIELDS, array_column($fields, 'key'));
        $this->assertSame('203.0.113.10', $fields[1]['value']);
        $this->assertSame([0, 0, 0], array_column($fields, 'encrypted'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Proxy origin: both directions

    private const OWN_VPS = '11111111-1111-4111-8111-111111111111';
    private const OTHER_VPS = '22222222-2222-4222-8222-222222222222';

    /** Client 77 owns Blesta service 500 (203.0.113.10); client 88 owns Blesta service 600 (198.51.100.99). */
    private function proxySetup(): FakeGateway
    {
        $own = $this->ref(500, 77);
        $other = $this->ref(600, 88);
        $this->store->put($own, new LinkState(null, self::OWN_VPS));
        $this->store->put($other, new LinkState(null, self::OTHER_VPS));
        $this->panel->clientServices = [77 => [500, self::SERVICE], 88 => [600]];
        $services = [
            self::OWN_VPS => Fixtures::service(['id' => self::OWN_VPS, 'server' => ['ipv4' => ['203.0.113.10']] + Fixtures::service()['server']], $own),
            self::OTHER_VPS => Fixtures::service(['id' => self::OTHER_VPS, 'server' => ['ipv4' => ['198.51.100.99']] + Fixtures::service()['server']], $other),
        ];
        return new FakeGateway([
            'getService' => fn (string $id): array => $services[$id],
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'createOrder' => Fixtures::order('paid', null, $this->ref()),
        ]);
    }

    private function proxyVars(string $ip, string $port = '27015'): array
    {
        return $this->vars([Provisioner::FIELD_HOSTNAME => '', Provisioner::FIELD_ORIGIN_IP => $ip, Provisioner::FIELD_ORIGIN_PORT => $port]);
    }

    private const PROXY_META = ['plan' => 'proxy-game', 'image' => '', 'proxy_profile' => 'game', 'proxy_ports' => 'udp:27015-27030'] + self::META;

    public function testProxyOriginFromTheClientsOwnServerIsOrdered(): void
    {
        $api = $this->proxySetup();
        $this->provisioner($api)->create($this->proxyVars('203.0.113.10'), self::PROXY_META, self::PRICING);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 27015], $item['origin']);
        $this->assertSame('game', $item['profile']);
        $this->assertArrayNotHasKey('hostname', $item);
        $this->assertArrayNotHasKey('imageId', $item);
    }

    public function testProxyOriginFromAnotherClientsServerIsRefusedAndNeverRead(): void
    {
        $api = $this->proxySetup();
        try {
            $this->provisioner($api)->create($this->proxyVars('198.51.100.99'), self::PROXY_META, self::PRICING);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
            $this->assertStringNotContainsString('198.51.100.99', $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('createOrder'));
        $read = array_map(static fn (array $c): string => $c['args'][0], $api->callsTo('getService'));
        $this->assertNotContains(self::OTHER_VPS, $read, 'another client\'s service is never even read');
    }

    public function testProxyOriginOutsideTheAccountOrWithoutAPortIsRefused(): void
    {
        $api = $this->proxySetup();
        foreach ([['8.8.8.8', '27015', 'origin_not_yours'], ['203.0.113.10', '', 'origin_invalid'], ['not-an-ip', '27015', 'origin_invalid']] as [$ip, $port, $code]) {
            try {
                $this->provisioner($api)->create($this->proxyVars($ip, $port), self::PROXY_META, self::PRICING);
                $this->fail('expected a refusal for ' . $ip . ':' . $port);
            } catch (ModuleException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle and actions

    public function testSuspendMarksThenPowersOffAndWaitsForThePowerOff(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('power_off'),
            'getAction#seq' => [Fixtures::action('power_off', 'running'), Fixtures::action('power_off', 'succeeded')],
        ]);
        $this->provisioner($api)->suspend(self::SERVICE, self::CLIENT);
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
            $this->provisioner($api)->suspend(self::SERVICE, self::CLIENT);
            $this->fail('a failed power-off must fail the suspend, so Blesta retries');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_failed', $e->errorCode);
        }
    }

    public function testLifecycleCallsLookUpTheServiceByReferenceWhenTheLinkIsLost(): void
    {
        // No stored link: terminate adopts the service Clouduxe holds for this Blesta service, then ends it.
        $api = new FakeGateway([
            'listServicesByReference' => [Fixtures::service([], $this->ref())],
            'listOrdersByReference' => [],
            'getService' => Fixtures::service([], $this->ref()),
            'terminate' => Fixtures::action('terminate'),
        ]);
        $this->provisioner($api)->cancel(self::SERVICE, self::CLIENT);
        $this->assertCount(1, $api->callsTo('terminate'));
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load($this->ref())->serviceId);
    }

    public function testCancelTerminates(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'terminate' => Fixtures::action('terminate')]);
        $this->provisioner($api)->cancel(self::SERVICE, self::CLIENT);
        $this->assertSame('cxm1.blesta.abc123def456.4210.terminate.g0', $api->keysFor('terminate')[0]);
    }

    public function testChangePackageUsesTheNewPackagePlanAndSkipsTheSamePlan(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
        $p = $this->provisioner($api);
        $p->changePackage(self::SERVICE, self::CLIENT, ['plan' => 'vps-nvme-8-mumbai'] + self::META);
        $this->assertSame('vps-nvme-8-mumbai', $api->callsTo('changePlan')[0]['args'][1]);
        $p->changePackage(self::SERVICE, self::CLIENT, self::META);
        $this->assertCount(1, $api->callsTo('changePlan'), 'the service is already on vps-nvme-4-mumbai');
    }

    public function testAnEditThatChangesThePlanOptionChangesThePlan(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
            'getAction' => Fixtures::action('plan_change', 'running'),
        ]);
        $p = $this->provisioner($api);
        $meta = self::ALLOWED + self::META;
        $old = ['plan' => 'vps-nvme-4-mumbai'];
        $this->assertNull($p->edit(self::SERVICE, self::CLIENT, $meta, [], $old, self::SELECTS), 'no plan option: nothing is sent');
        $this->assertNull($p->edit(self::SERVICE, self::CLIENT, $meta, $old, $old, self::SELECTS), 'same plan: nothing is sent');
        $this->assertNotNull($p->edit(self::SERVICE, self::CLIENT, $meta, ['plan' => 'vps-nvme-8-mumbai'], $old, self::SELECTS));
        $this->assertCount(1, $api->callsTo('changePlan'));

        // A later edit that leaves the option as it was (a note, a renew date) sends nothing, even with the change pending.
        $now = ['plan' => 'vps-nvme-8-mumbai'];
        $this->assertNull($p->edit(self::SERVICE, self::CLIENT, $meta, $now, $now, self::SELECTS));
        $this->assertCount(1, $api->callsTo('changePlan'));

        // An edit to a plan off the allow-list is refused before any call.
        try {
            $p->edit(self::SERVICE, self::CLIENT, $meta, ['plan' => 'dedicated-epyc-64'], $now, self::SELECTS);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_option_not_allowed', $e->errorCode);
        }
        $this->assertCount(1, $api->callsTo('changePlan'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A proxy's origin, checked again on unsuspend and plan change

    /** A suspended proxy (service 4210, client 77) that forwards to 203.0.113.10, client 77's VPS (service 500). */
    private function existingProxy(string $vpsIp, string $vpsStatus = 'active'): FakeGateway
    {
        $proxyRef = $this->ref();
        $vpsRef = $this->ref(500, 77);
        $this->store->put($proxyRef, new LinkState(null, 'p-1', null, true, [], null, null, '203.0.113.10', 27015));
        $this->store->put($vpsRef, new LinkState(null, self::OWN_VPS));
        $this->panel->suspendedServices = [77 => [500]];
        $proxy = Fixtures::service(['id' => 'p-1', 'type' => 'proxy', 'server' => null, 'planId' => 'proxy-1', 'metadata' => $proxyRef->metadata() + ['panelSuspended' => '1']], $proxyRef);
        $vps = Fixtures::service(['id' => self::OWN_VPS, 'status' => $vpsStatus, 'server' => ['ipv4' => [$vpsIp]] + Fixtures::service()['server']], $vpsRef);
        return new FakeGateway([
            'getService' => fn (string $id): array => $id === 'p-1' ? $proxy : $vps,
            'updateService' => $proxy,
            'listPlanOptions' => [['planId' => 'proxy-2'], ['planId' => 'proxy-3']],
            'changePlan' => Fixtures::action('plan_change'),
            'getAction' => Fixtures::action('plan_change', 'running'),
        ]);
    }

    public function testUnsuspendAndPlanChangeOfAProxyWhoseOriginLeftTheClientAreRefused(): void
    {
        $api = $this->existingProxy('198.51.100.7');
        $p = $this->provisioner($api);
        foreach ([
            fn () => $p->unsuspend(self::SERVICE, self::CLIENT),
            fn () => $p->changePackage(self::SERVICE, self::CLIENT, ['plan' => 'proxy-2'] + self::PROXY_META),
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

    public function testUnsuspendOfAProxyWhoseOriginIsStillTheClientsRuns(): void
    {
        // The VPS is suspended in Blesta and on Clouduxe: it is still the client's own, so the proxy may come back.
        $api = $this->existingProxy('203.0.113.10', 'suspended');
        $this->provisioner($api)->unsuspend(self::SERVICE, self::CLIENT);
        $this->assertCount(1, $api->callsTo('updateService'));
    }

    public function testEveryCallThatRechecksTheOriginPassesTheClientsServices(): void
    {
        $api = $this->existingProxy('203.0.113.10', 'suspended');
        $p = $this->provisioner($api);
        $p->unsuspend(self::SERVICE, self::CLIENT);
        $p->changePackage(self::SERVICE, self::CLIENT, ['plan' => 'proxy-2'] + self::PROXY_META);
        $p->edit(self::SERVICE, self::CLIENT, ['allowed_plans' => 'proxy-3'] + self::PROXY_META, ['plan' => 'proxy-3'], ['plan' => 'proxy-2'], ['plan' => 'select']);
        $asked = array_filter($this->panel->serviceQueries, static fn (array $q): bool => $q['client'] === self::CLIENT && $q['exclude'] === self::SERVICE && $q['suspended']);
        $this->assertCount(3, $asked, 'unsuspend, package change and edit each asked Blesta for the client\'s active and suspended services');
    }

    public function testCustomerActionsAnswerCustomerSafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service(['status' => 'suspended', 'suspensionReason' => 'overdue'], $this->ref())]);
        try {
            $this->provisioner($api)->clientAction(self::SERVICE, self::CLIENT, self::META, 'restart');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame(ErrorCatalog::CUSTOMER_SUSPENDED, $e->customerMessage);
        }
    }

    public function testCustomerRebuildIsOffUnlessThePackageAllowsIt(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $p = $this->provisioner($api);
        try {
            $p->clientAction(self::SERVICE, self::CLIENT, self::META, 'reset_password');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('not available', $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $p->clientAction(self::SERVICE, self::CLIENT, ['customer_rebuild' => 'true'] + self::META, 'reset_password');
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
    }

    private const IMAGES = [
        ['object' => 'image', 'id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux'],
        ['object' => 'image', 'id' => 'windows-2022', 'name' => 'Windows Server 2022', 'family' => 'windows'],
    ];

    public function testCustomerReinstallOnlyTakesALinuxImageOfThisServerAndSendsTheKeys(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listImages' => self::IMAGES,
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $meta = ['customer_rebuild' => 'true', 'ssh_key_ids' => self::KEYS[0]] + self::META;
        foreach (['some-other-image', 'windows-2022'] as $image) {
            try {
                $this->provisioner($api)->clientAction(self::SERVICE, self::CLIENT, $meta, 'reinstall', $image);
                $this->fail('expected a refusal for ' . $image);
            } catch (ModuleException $e) {
                $this->assertSame([], $api->callsTo('reinstall'));
            }
        }
        $this->provisioner($api)->clientAction(self::SERVICE, self::CLIENT, $meta, 'reinstall', 'ubuntu-24.04');
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'sshKeyIds' => self::KEYS], array_intersect_key($api->callsTo('reinstall')[0]['args'][1], ['imageId' => 1, 'sshKeyIds' => 1]));
    }

    public function testReinstallIsOffAndRefusedWithoutSshKeys(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listImages' => self::IMAGES,
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $p = $this->provisioner($api);
        $meta = ['customer_rebuild' => 'true'] + self::META;
        foreach ([fn () => $p->adminAction(self::SERVICE, self::CLIENT, $meta, 'reinstall'), fn () => $p->clientAction(self::SERVICE, self::CLIENT, $meta, 'reinstall', 'ubuntu-24.04')] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('cx_reinstall_off', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('reinstall'));
        $view = $p->view(self::SERVICE, self::CLIENT, $meta, true);
        $this->assertFalse($view['canReinstall']);
        $this->assertTrue($view['canResetPassword'], 'a password reset is emailed, so it needs no key');
        $this->assertSame([], $view['images']);
    }

    public function testAdminReinstallKeepsTheCurrentImage(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listImages' => self::IMAGES,
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $this->provisioner($api)->adminAction(self::SERVICE, self::CLIENT, ['ssh_key_ids' => self::KEYS[0]] + self::META, 'reinstall');
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'hostname' => 'node1.acme.example', 'sshKeyIds' => self::KEYS], $api->callsTo('reinstall')[0]['args'][1]);
    }

    public function testUnknownActionsAreRefusedWithoutACall(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref())]);
        $this->expectException(ModuleException::class);
        try {
            $this->provisioner($api)->clientAction(self::SERVICE, self::CLIENT, self::META, 'terminate');
        } finally {
            $this->assertSame([], $api->callsTo('terminate'));
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Views

    public function testCustomerViewHasNoClouduxeIdsAndAdminViewDoes(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'getUsage' => ['inboundBytes' => 1073741824, 'outboundBytes' => 0, 'allowanceBytes' => null, 'periodEnd' => '2026-12-31']]);
        $p = $this->provisioner($api);
        $customer = $p->view(self::SERVICE, self::CLIENT, self::META, true);
        $this->assertTrue($customer['ready']);
        $this->assertTrue($customer['canPower']);
        $this->assertFalse($customer['canReinstall']);
        $this->assertFalse($customer['canResetPassword'], 'customer reinstall and reset are off for this package');
        $this->assertArrayNotHasKey('Clouduxe service id', $customer['fields']);
        $this->assertSame('203.0.113.10', explode(',', $customer['fields']['IPv4'])[0]);
        $this->assertSame('1.0 GB', $customer['usage']['used']);
        $admin = $p->view(self::SERVICE, self::CLIENT, self::META, false);
        $this->assertSame(Fixtures::SERVICE_ID, $admin['fields']['Clouduxe service id']);
    }

    public function testAViewNeverThrowsAndShowsTheCustomerOnlySafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => FakeGateway::fail('getService', 'token_revoked', 401, 'authentication_error')]);
        $view = $this->provisioner($api)->view(self::SERVICE, self::CLIENT, self::META, true);
        $this->assertFalse($view['ready']);
        $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $view['message']);
        $this->assertNotEmpty($this->panel->logs);
        $this->assertFalse($this->panel->logs[0]['success']);
    }

    public function testANeverOrderedServiceShowsNotSetUp(): void
    {
        $view = $this->provisioner(new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => []]))->view(self::SERVICE, self::CLIENT, self::META, false);
        $this->assertFalse($view['ready']);
        $this->assertStringContainsString('Not ordered', (string) $view['message']);
    }

    public function testLogsCarryOnlyTheServiceId(): void
    {
        $this->provisioner(new FakeGateway())->log('create', self::SERVICE, 'failed with cxk_live_abcdef123', false);
        $this->assertSame(['service_id' => self::SERVICE], $this->panel->logs[0]['data']);
        $this->assertStringNotContainsString('abcdef123', $this->panel->logs[0]['response']);
    }
}
