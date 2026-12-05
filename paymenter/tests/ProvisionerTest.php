<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Paymenter\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use Clouduxe\BillingModules\Paymenter\Provisioner;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private const INSTALL = 'abc123def456';
    private const SERVICE = 318;
    private const USER = 77;

    private const SETTINGS = [
        'plan' => 'vps-nvme-4-mumbai',
        'image' => 'ubuntu-24.04',
        'cycle' => 'match',
        'hostname_domain' => 'servers.example.net',
        'proxy_profile' => '',
        'proxy_ports' => '',
        'customer_rebuild' => '0',
    ];

    private const MONTHLY = ['period' => 1, 'unit' => 'month', 'type' => 'recurring'];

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

    private function ref(int $serviceId = self::SERVICE, int $userId = self::USER): PanelRef
    {
        return new PanelRef('paymenter', self::INSTALL, $serviceId, $userId);
    }

    private function linked(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    private function create(FakeGateway $api, array $settings = self::SETTINGS, array $checkout = ['hostname' => 'node1.acme.example'], array $billing = self::MONTHLY, array $options = [], array $types = []): void
    {
        $this->provisioner($api)->create(self::SERVICE, self::USER, $billing, $settings, $options, $checkout, $types);
    }

    private function orderApi(): FakeGateway
    {
        return new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ordering

    public function testCreateOrdersWithThePaymenterServiceIdInTheKeyAndReference(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
        $this->create($api);
        $this->assertSame('cxm1.paymenter.abc123def456.318.create.g0', $api->keysFor('createOrder')[0]);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame('paymenter:abc123def456:318', $item['reference']);
        $this->assertSame('77', $item['metadata']['panelClientId']);
        $this->assertSame('vps-nvme-4-mumbai', $item['planId']);
        $this->assertSame(1, $item['billingCycleMonths']);
        $this->assertSame('node1.acme.example', $item['hostname']);
        $this->assertSame('ubuntu-24.04', $item['imageId']);
    }

    public function testARetriedCreateJobReusesTheKeyAndNeverOrdersTwice(): void
    {
        $api = new FakeGateway([
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'createOrder#seq' => [FakeGateway::fail('createOrder', ApiFailure::CONNECTION, null), Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())],
        ]);
        try {
            $this->create($api);
            $this->fail('the lost answer must fail the job');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::UNKNOWN, $e->retry);
        }
        $this->create($api);
        $keys = $api->keysFor('createOrder');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
    }

    public function testCycleFollowsThePlanPeriod(): void
    {
        $this->assertSame(1, Provisioner::cycle(self::SETTINGS, self::MONTHLY));
        $this->assertSame(3, Provisioner::cycle(self::SETTINGS, ['period' => 3, 'unit' => 'month', 'type' => 'recurring']));
        $this->assertSame(24, Provisioner::cycle(self::SETTINGS, ['period' => 2, 'unit' => 'year', 'type' => 'recurring']));
        $this->assertSame(12, Provisioner::cycle(['cycle' => '12'] + self::SETTINGS, ['period' => 1, 'unit' => 'day', 'type' => 'recurring']), 'a fixed setting wins');
        foreach ([['period' => 1, 'unit' => 'week', 'type' => 'recurring'], ['period' => 0, 'unit' => 'month', 'type' => 'one-time'], ['period' => 0, 'unit' => 'month', 'type' => 'free']] as $billing) {
            try {
                Provisioner::cycle(self::SETTINGS, $billing);
                $this->fail('expected no match for ' . json_encode($billing));
            } catch (ModuleException $e) {
                $this->assertSame('cycle_unavailable', $e->errorCode);
            }
        }
    }

    private const ALLOWED = ['allowed_plans' => 'vps-nvme-4-singapore, vps-nvme-8-mumbai', 'allowed_images' => 'debian-12'];
    private const SELECTS = ['plan' => 'select', 'os' => 'radio'];

    public function testSelectOptionsOnTheAllowListOverridePlanAndImage(): void
    {
        $spec = $this->provisioner(new FakeGateway())->spec(self::SERVICE, self::USER, self::MONTHLY, self::ALLOWED + self::SETTINGS, ['plan' => 'vps-nvme-4-singapore', 'os' => 'debian-12'], ['hostname' => 'node1'], self::SELECTS);
        $this->assertSame('vps-nvme-4-singapore', $spec->planId);
        $this->assertSame('debian-12', $spec->imageId);
        $this->assertSame('srv318.servers.example.net', $spec->hostname);
    }

    public function testAnOptionValueOffTheAllowListIsRefusedBeforeAnyOrder(): void
    {
        foreach ([['plan' => 'dedicated-epyc-64'], ['os' => 'windows-2022']] as $options) {
            $api = $this->orderApi();
            try {
                $this->create($api, self::ALLOWED + self::SETTINGS, ['hostname' => 'node1.acme.example'], self::MONTHLY, $options, self::SELECTS);
                $this->fail('expected a refusal for ' . json_encode($options));
            } catch (ModuleException $e) {
                $this->assertSame('cx_option_not_allowed', $e->errorCode);
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
    }

    public function testAPlanOptionThatIsNotASelectIsRefusedBeforeAnyOrder(): void
    {
        foreach ([['plan' => 'text'], ['plan' => 'slider'], []] as $types) {
            $api = $this->orderApi();
            try {
                $this->create($api, self::ALLOWED + self::SETTINGS, ['hostname' => 'node1.acme.example'], self::MONTHLY, ['plan' => 'vps-nvme-8-mumbai'], $types);
                $this->fail('expected a refusal for ' . json_encode($types));
            } catch (ModuleException $e) {
                $this->assertSame('cx_option_free_text', $e->errorCode);
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
    }

    public function testARerunCreateOnALinkedServiceBuildsNoSpec(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref())]);
        // An off-list option would refuse if the spec were built; a linked service never builds it.
        $this->create($api, self::SETTINGS, [], self::MONTHLY, ['plan' => 'dedicated-epyc-64'], self::SELECTS);
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Proxy origin: both directions

    private const OWN_VPS = '11111111-1111-4111-8111-111111111111';
    private const OTHER_VPS = '22222222-2222-4222-8222-222222222222';
    private const PROXY = ['plan' => 'proxy-game', 'image' => '', 'proxy_profile' => 'game', 'proxy_ports' => 'udp:27015-27030'] + self::SETTINGS;

    /** User 77 owns Paymenter service 500 (203.0.113.10); user 88 owns Paymenter service 600 (198.51.100.99). */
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

    public function testProxyOriginFromTheUsersOwnServerIsOrdered(): void
    {
        $api = $this->proxySetup();
        $this->create($api, self::PROXY, ['origin_ip' => '203.0.113.10', 'origin_port' => '27015']);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 27015], $item['origin']);
        $this->assertArrayNotHasKey('hostname', $item);
    }

    public function testProxyOriginFromAnotherUsersServerIsRefusedAndNeverRead(): void
    {
        $api = $this->proxySetup();
        try {
            $this->create($api, self::PROXY, ['origin_ip' => '198.51.100.99', 'origin_port' => '27015']);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
        }
        $this->assertSame([], $api->callsTo('createOrder'));
        $read = array_map(static fn (array $c): string => $c['args'][0], $api->callsTo('getService'));
        $this->assertNotContains(self::OTHER_VPS, $read);
    }

    public function testProxyOriginOutsideTheAccountOrWithoutAPortIsRefused(): void
    {
        $api = $this->proxySetup();
        foreach ([['8.8.8.8', '27015', 'origin_not_yours'], ['203.0.113.10', '', 'origin_invalid']] as [$ip, $port, $code]) {
            try {
                $this->create($api, self::PROXY, ['origin_ip' => $ip, 'origin_port' => $port]);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    public function testSuspendMarksThenPowersOffAndTerminateUsesItsOwnKey(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('power_off'),
            'getAction' => Fixtures::action('power_off', 'succeeded'),
            'terminate' => Fixtures::action('terminate'),
        ]);
        $p = $this->provisioner($api);
        $p->suspend(self::SERVICE, self::USER);
        $this->assertSame(['metadata' => ['panelSuspended' => '1']], $api->callsTo('updateService')[0]['args'][1]);
        $this->assertSame('poweroff', $api->callsTo('power')[0]['args'][1]);
        $this->assertCount(1, $api->callsTo('getAction'), 'the suspend waits for the power-off to finish');
        $p->terminate(self::SERVICE, self::USER);
        $this->assertSame('cxm1.paymenter.abc123def456.318.terminate.g0', $api->keysFor('terminate')[0]);
    }

    public function testASuspendWhosePowerOffNeverFinishesIsReportedAsPending(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('power_off'),
            'getAction' => Fixtures::action('power_off', 'running'),
        ]);
        try {
            $this->provisioner($api)->suspend(self::SERVICE, self::USER);
            $this->fail('a power-off still running must not be reported as suspended');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_pending', $e->errorCode);
        }
    }

    public function testUpgradeUsesTheNewProductPlanAndSkipsTheSamePlan(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
        $p = $this->provisioner($api);
        $p->upgrade(self::SERVICE, self::USER, ['plan' => 'vps-nvme-8-mumbai'] + self::SETTINGS, []);
        $this->assertSame('vps-nvme-8-mumbai', $api->callsTo('changePlan')[0]['args'][1]);
        $p->upgrade(self::SERVICE, self::USER, self::SETTINGS, []);
        $this->assertCount(1, $api->callsTo('changePlan'));
    }

    public function testADowngradeIsRefusedAndSaysTheServerStaysOnItsPlan(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => Fixtures::service([], $this->ref()),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
        ]);
        try {
            $this->provisioner($api)->upgrade(self::SERVICE, self::USER, ['plan' => 'vps-nvme-2-mumbai'] + self::SETTINGS, []);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('stays on plan vps-nvme-4-mumbai', $e->getMessage());
            $this->assertStringContainsString('move it back', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A proxy's origin, checked again on unsuspend and upgrade

    /** A suspended proxy (service 318, user 77) that forwards to 203.0.113.10, user 77's VPS (service 500). */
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
            'listPlanOptions' => [['planId' => 'proxy-2']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
    }

    public function testUnsuspendAndUpgradeOfAProxyWhoseOriginLeftTheUserAreRefused(): void
    {
        $api = $this->existingProxy('198.51.100.7');
        $p = $this->provisioner($api);
        foreach ([
            fn () => $p->unsuspend(self::SERVICE, self::USER),
            fn () => $p->upgrade(self::SERVICE, self::USER, ['plan' => 'proxy-2'] + self::PROXY, []),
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

    public function testUnsuspendAndUpgradeOfAProxyWhoseOriginIsStillTheUsersRunAndPassTheServices(): void
    {
        $api = $this->existingProxy('203.0.113.10', 'suspended');
        $p = $this->provisioner($api);
        $p->unsuspend(self::SERVICE, self::USER);
        $p->upgrade(self::SERVICE, self::USER, ['plan' => 'proxy-2'] + self::PROXY, []);
        $this->assertCount(1, $api->callsTo('updateService'));
        $this->assertCount(1, $api->callsTo('changePlan'));
        $asked = array_filter($this->panel->serviceQueries, static fn (array $q): bool => $q['user'] === self::USER && $q['exclude'] === self::SERVICE && $q['suspended']);
        $this->assertCount(2, $asked, 'unsuspend and upgrade each asked Paymenter for the user\'s active and suspended services');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Your customer's page and buttons

    public function testActionsShowCustomerFieldsAndPowerButtonsOnly(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'getUsage' => ['inboundBytes' => 1073741824, 'outboundBytes' => 0, 'allowanceBytes' => null]]);
        $actions = $this->provisioner($api)->actions(self::SERVICE, self::USER, self::SETTINGS);
        $labels = array_column($actions, 'label');
        $this->assertContains('IPv4', $labels);
        $this->assertContains('Traffic this period', $labels);
        $this->assertNotContains('Clouduxe service id', $labels);
        $this->assertNotContains('Reset root password', $labels);
        $functions = array_values(array_filter(array_column($actions, 'function')));
        $this->assertSame(array_keys(Provisioner::CUSTOMER_BUTTONS), $functions);
        $this->assertStringNotContainsString(Fixtures::SERVICE_ID, (string) json_encode($actions));
    }

    public function testASuspendedServiceShowsNoButtons(): void
    {
        $this->linked();
        $service = Fixtures::service(['metadata' => $this->ref()->metadata() + ['panelSuspended' => '1']], $this->ref());
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID, null, true));
        $api = new FakeGateway(['getService' => $service, 'getUsage' => ['inboundBytes' => 0, 'outboundBytes' => 0, 'allowanceBytes' => null]]);
        $actions = $this->provisioner($api)->actions(self::SERVICE, self::USER, ['customer_rebuild' => '1'] + self::SETTINGS);
        $this->assertSame([], array_values(array_filter(array_column($actions, 'function'))));
    }

    public function testAServiceWithNothingOnClouduxeSaysSetUpThenDelayed(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => []]);
        $p = $this->provisioner($api);
        $this->assertSame('Your server is being set up.', $p->actions(self::SERVICE, self::USER, self::SETTINGS, 600)[0]['text']);
        $this->assertSame('Your server is being set up.', $p->actions(self::SERVICE, self::USER, self::SETTINGS)[0]['text'], 'no age known: no claim of a delay');
        $this->assertStringContainsString('delayed', $p->actions(self::SERVICE, self::USER, self::SETTINGS, Provisioner::DELAYED_AFTER_SECONDS + 1)[0]['text']);
    }

    public function testActionsNeverThrow(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => FakeGateway::fail('getService', 'token_revoked', 401, 'authentication_error')]);
        $actions = $this->provisioner($api)->actions(self::SERVICE, self::USER, self::SETTINGS);
        $this->assertSame([['type' => 'text', 'label' => 'Status', 'text' => 'Details are not available right now. Please try again later.']], $actions);
        $this->assertStringNotContainsString('revoked', (string) json_encode($actions));
    }

    public function testCustomerButtonsAnswerCustomerSafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service(['status' => 'suspended', 'suspensionReason' => 'overdue'], $this->ref())]);
        try {
            $this->provisioner($api)->customerAction(self::SERVICE, self::USER, self::SETTINGS, 'restart');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame(ErrorCatalog::CUSTOMER_SUSPENDED, $e->customerMessage);
        }
    }

    public function testCustomerPasswordResetIsOffUnlessTheProductAllowsIt(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $p = $this->provisioner($api);
        try {
            $p->customerAction(self::SERVICE, self::USER, self::SETTINGS, 'reset_password');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('not available', $e->customerMessage);
        }
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $p->customerAction(self::SERVICE, self::USER, ['customer_rebuild' => '1'] + self::SETTINGS, 'reset_password');
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
    }

    public function testCustomerCannotReachDestructiveActions(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref())]);
        foreach (['terminate', 'reinstall', 'unsuspend'] as $name) {
            try {
                $this->provisioner($api)->customerAction(self::SERVICE, self::USER, ['customer_rebuild' => '1'] + self::SETTINGS, $name);
                $this->fail('expected a refusal for ' . $name);
            } catch (ModuleException $e) {
                $this->assertSame('cx_refused', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertSame([], $api->callsTo('reinstall'));
    }
}
