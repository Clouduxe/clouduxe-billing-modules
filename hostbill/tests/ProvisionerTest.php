<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use Clouduxe\BillingModules\Hostbill\HostbillStorage;
use Clouduxe\BillingModules\Hostbill\Provisioner;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private const INSTALL = 'abc123def456';
    private const ACCOUNT = 9031;
    private const ADDRESS = 'web1:/var/www/hostbill/includes/modules/Hosting/clouduxe';

    private const VARS = [
        'plan' => 'vps-nvme-4-mumbai',
        'image' => 'ubuntu-24.04',
        'cycle' => '1 month',
        'hostname_domain' => 'servers.example.net',
    ];

    /** Plan types, as Clouduxe answers getPlan. */
    private const PLAN_TYPES = [
        'vps-nvme-4-mumbai' => 'vps',
        'vps-nvme-8-mumbai' => 'vps',
        'dedicated-epyc-64' => 'dedicated',
        'proxy-game' => 'proxy',
        'mystery' => null,
    ];

    private FakePanel $panel;
    private MemoryLinkStore $store;
    private float $now = 1000.0;
    private string $address = self::ADDRESS;
    private string $confirm = '';

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        $this->store = new MemoryLinkStore();
    }

    /** The module's own wiring: the address guard over the panel, a fake clock and sleep. */
    private function provisioner(FakeGateway $api): Provisioner
    {
        $guard = Provisioner::writeGuard($this->panel, fn (): string => $this->address, $this->confirm);
        $manager = new ServiceManager($api, $this->store, $guard, 20, function (int $s): void {
            $this->now += $s;
        }, fn (): float => $this->now);
        return new Provisioner($manager, $this->panel, self::INSTALL);
    }

    private function ref(int $accountId = self::ACCOUNT): PanelRef
    {
        return new PanelRef('hostbill', self::INSTALL, $accountId);
    }

    private function linked(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    private static function plan(string $id): array
    {
        $type = self::PLAN_TYPES[$id] ?? null;
        return ['object' => 'plan', 'id' => $id] + ($type === null ? [] : ['type' => $type]);
    }

    private function orderApi(array $over = []): FakeGateway
    {
        return new FakeGateway($over + [
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
            'getPlan' => fn (string $id): array => self::plan($id),
            'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref()),
            'getService' => Fixtures::service([], $this->ref()),
        ]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ordering

    public function testCreateOrdersWithTheAccountIdInTheKeyAndReference(): void
    {
        $api = $this->orderApi();
        $this->provisioner($api)->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
        $this->assertSame('cxm1.hostbill.abc123def456.9031.create.g0', $api->keysFor('createOrder')[0]);
        $item = $api->callsTo('createOrder')[0]['args'][0]['items'][0];
        $this->assertSame('hostbill:abc123def456:9031', $item['reference']);
        $this->assertSame(['panel' => 'hostbill', 'panelInstall' => self::INSTALL, 'panelServiceId' => '9031'], $item['metadata'], 'no client id: HostBill hands the module none it can trust');
        $this->assertSame('vps-nvme-4-mumbai', $item['planId']);
        $this->assertSame(1, $item['billingCycleMonths']);
        $this->assertSame('node1.acme.example', $item['hostname']);
        $this->assertSame('ubuntu-24.04', $item['imageId']);
        $this->assertArrayNotHasKey('origin', $item);
        $this->assertSame([strtolower(self::ADDRESS)], $this->panel->recorded, 'the first change records the address');
    }

    public function testARetriedCreateReusesTheKeyAndALinkedCreateOrdersNothing(): void
    {
        $api = $this->orderApi(['createOrder#seq' => [FakeGateway::fail('createOrder', ApiFailure::CONNECTION, null), Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]]);
        $p = $this->provisioner($api);
        try {
            $p->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
            $this->fail('the lost answer must fail the create');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::UNKNOWN, $e->retry);
        }
        $p->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
        $keys = $api->keysFor('createOrder');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1], 'the retry sends the same key, so Clouduxe answers the first order');
        $out = $p->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
        $this->assertCount(2, $api->callsTo('createOrder'));
        $this->assertStringContainsString('Nothing was ordered', $out->adminMessage);
    }

    public function testACreateFoundByReferenceIsAdoptedNotOrderedAgain(): void
    {
        $api = $this->orderApi(['listServicesByReference' => [Fixtures::service([], $this->ref())]]);
        $this->provisioner($api)->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
        $this->assertSame([], $api->callsTo('createOrder'));
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load($this->ref())->serviceId);
    }

    public function testEveryCallWithoutARealAccountIdIsRefusedBeforeAnyCall(): void
    {
        foreach ([0, -5] as $account) {
            $api = $this->orderApi();
            $p = $this->provisioner($api);
            foreach ([
                fn () => $p->create($account, self::VARS, 'node1.acme.example'),
                fn () => $p->suspend($account),
                fn () => $p->unsuspend($account),
                fn () => $p->terminate($account),
                fn () => $p->changePackage($account, self::VARS),
                fn () => $p->changePassword($account),
            ] as $call) {
                try {
                    $call();
                    $this->fail('expected a refusal');
                } catch (ModuleException $e) {
                    $this->assertSame('account_id_missing', $e->errorCode);
                }
            }
            $this->assertSame([], $api->calls, 'without an id, two accounts would share one reference: nothing is read or sent');
            $this->assertSame([], $this->store->rows);
            $this->assertFalse($p->view($account, self::VARS)['ready']);
        }
    }

    public function testAProxyOrUnknownPlanIsRefusedBeforeAnyOrder(): void
    {
        foreach (['proxy-game' => 'proxy', 'mystery' => 'unknown'] as $plan => $type) {
            $api = $this->orderApi();
            try {
                $this->provisioner($api)->create(self::ACCOUNT, ['plan' => $plan] + self::VARS, 'node1.acme.example');
                $this->fail('expected a refusal for ' . $plan);
            } catch (ModuleException $e) {
                $this->assertSame('cx_plan_type_unsupported', $e->errorCode);
                $this->assertStringContainsString($type, $e->getMessage());
            }
            $this->assertSame([], $api->callsTo('createOrder'));
        }
        $api = $this->orderApi();
        $this->provisioner($api)->create(self::ACCOUNT, ['plan' => 'dedicated-epyc-64'] + self::VARS, 'node1.acme.example');
        $this->assertCount(1, $api->callsTo('createOrder'), 'a Dedicated plan is ordered');
    }

    public function testThePlanListOffersOnlyVpsAndDedicatedPlans(): void
    {
        $api = new FakeGateway(['listPlans' => fn (?string $type): array => match ($type) {
            'vps' => [['id' => 'vps-nvme-4-mumbai', 'name' => 'VPS 4', 'region' => 'mumbai']],
            'dedicated' => [['id' => 'dedicated-epyc-64', 'name' => 'EPYC 64']],
            default => [['id' => 'proxy-game', 'name' => 'Game proxy']],
        }]);
        $list = $this->provisioner($api)->planList();
        $this->assertSame(['vps-nvme-4-mumbai', 'dedicated-epyc-64'], array_column($list, 0));
        $this->assertSame(['vps', 'dedicated'], array_map(static fn (array $c): ?string => $c['args'][0], $api->callsTo('listPlans')));
    }

    public function testTheCycleIsTheFixedOptionAndAnEmptyPlanIsRefused(): void
    {
        $this->assertSame(36, Provisioner::cycle(['cycle' => '36 months']));
        $this->assertSame(12, Provisioner::cycle(['cycle' => '12 Months']));
        $this->assertSame(1, Provisioner::cycle(['cycle' => '1 month']));
        // A bare number would be a list index if HostBill stored one: index 3 is "12 months", so it is never read as months.
        foreach (['', 'match', '2', '1', '3', '36', '2 months', '1 months', '12 months!'] as $setting) {
            try {
                Provisioner::cycle(['cycle' => $setting]);
                $this->fail('expected a refusal for ' . $setting);
            } catch (ModuleException $e) {
                $this->assertSame('cycle_unavailable', $e->errorCode);
            }
        }
        $api = $this->orderApi();
        try {
            $this->provisioner($api)->create(self::ACCOUNT, ['plan' => ''] + self::VARS, 'node1.acme.example');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_plan_missing', $e->errorCode);
        }
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    public function testASingleLabelDomainFallsBackToTheHostnameDomain(): void
    {
        $spec = $this->provisioner($this->orderApi())->spec(self::ACCOUNT, self::VARS, 'node1');
        $this->assertSame('srv9031.servers.example.net', $spec->hostname);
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
        $this->provisioner($api)->suspend(self::ACCOUNT);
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
            $this->provisioner($api)->suspend(self::ACCOUNT);
            $this->fail('a failed power-off must fail the suspend');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_failed', $e->errorCode);
        }
    }

    public function testUnsuspendClearsTheMarkAndBoots(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID, null, true));
        $api = new FakeGateway([
            'getService' => Fixtures::service(['metadata' => $this->ref()->metadata() + ['panelSuspended' => '1'], 'server' => ['powerState' => 'stopped'] + Fixtures::service()['server']], $this->ref()),
            'updateService' => Fixtures::service([], $this->ref()),
            'power' => Fixtures::action('boot'),
        ]);
        $this->provisioner($api)->unsuspend(self::ACCOUNT);
        $this->assertCount(1, $api->callsTo('updateService'));
        $this->assertFalse($this->store->load($this->ref())->panelSuspended);
    }

    public function testTerminateWithoutALinkAdoptsByReferenceThenTerminates(): void
    {
        $api = new FakeGateway([
            'listServicesByReference' => [Fixtures::service([], $this->ref())],
            'listOrdersByReference' => [],
            'getService' => Fixtures::service([], $this->ref()),
            'terminate' => Fixtures::action('terminate'),
        ]);
        $this->provisioner($api)->terminate(self::ACCOUNT);
        $this->assertSame('cxm1.hostbill.abc123def456.9031.terminate.g0', $api->keysFor('terminate')[0]);
    }

    public function testTerminateOfAServiceAlreadyEndedOnClouduxeSucceeds(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'terminate' => FakeGateway::fail('terminate', 'service_ended', 409, 'conflict_error')]);
        $this->assertStringContainsString('Already ended', $this->provisioner($api)->terminate(self::ACCOUNT)->adminMessage);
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

    public function testAPackageChangeIsSentOnceAndADowngradeSaysMoveItBack(): void
    {
        $this->linked();
        $api = $this->planApi();
        $p = $this->provisioner($api);
        $p->changePackage(self::ACCOUNT, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS);
        $p->changePackage(self::ACCOUNT, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS);
        $this->assertCount(1, $api->callsTo('changePlan'), 'a plan change already waiting is not sent again');
        try {
            $p->changePackage(self::ACCOUNT, ['plan' => 'vps-nvme-2-mumbai'] + self::VARS);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('plan_change_not_allowed', $e->errorCode);
            $this->assertStringContainsString('move it back', $e->getMessage());
        }
        $this->assertCount(1, $api->callsTo('changePlan'));
    }

    public function testAPasswordChangeIsNeverSent(): void
    {
        $this->linked();
        $api = $this->planApi();
        try {
            $this->provisioner($api)->changePassword(self::ACCOUNT);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_password_not_sent', $e->errorCode);
            // A client may trigger it: both texts are the one neutral message, naming no supplier.
            $this->assertSame(Provisioner::PASSWORD_NOT_APPLIED, $e->getMessage());
            $this->assertSame(Provisioner::PASSWORD_NOT_APPLIED, $e->customerMessage);
            $this->assertStringNotContainsStringIgnoringCase('clouduxe', $e->getMessage());
        }
        $this->assertSame([], $api->calls);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // No origin, ever

    public function testNoStateTheModuleWritesHoldsAnOrigin(): void
    {
        $api = $this->orderApi();
        $this->provisioner($api)->create(self::ACCOUNT, self::VARS, 'node1.acme.example');
        $state = $this->store->load($this->ref());
        $this->assertNull($state->originIp);
        $this->assertNull($state->originPort);
    }

    public function testAProxyStateFoundHereIsRefusedOnUnsuspendAndPlanChange(): void
    {
        // A proxy made for this account some other way: with no own services passed, its origin can never pass.
        $proxyRef = $this->ref();
        $this->store->put($proxyRef, new LinkState(null, 'p-1', null, true, [], null, null, '203.0.113.10', 27015));
        $proxy = Fixtures::service(['id' => 'p-1', 'type' => 'proxy', 'server' => null, 'planId' => 'proxy-1', 'metadata' => $proxyRef->metadata() + ['panelSuspended' => '1']], $proxyRef);
        $api = new FakeGateway(['getService' => $proxy, 'updateService' => $proxy, 'listPlanOptions' => [['planId' => 'proxy-2']], 'changePlan' => Fixtures::action('plan_change')]);
        $p = $this->provisioner($api);
        foreach ([fn () => $p->unsuspend(self::ACCOUNT), fn () => $p->changePackage(self::ACCOUNT, ['plan' => 'proxy-2'] + self::VARS)] as $call) {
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

    // ---------------------------------------------------------------------------------------------------------------
    // A copy of the panel: both directions

    public function testChangesRunAtTheRecordedAddressAndPauseAtAnother(): void
    {
        $this->linked();
        $this->panel->address = strtolower(self::ADDRESS);
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'terminate' => Fixtures::action('terminate'), 'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']], 'changePlan' => Fixtures::action('plan_change')]);

        $this->provisioner($api)->changePackage(self::ACCOUNT, ['plan' => 'vps-nvme-8-mumbai'] + self::VARS);
        $this->assertCount(1, $api->callsTo('changePlan'), 'same address: runs');

        $this->address = 'staging2:/srv/hostbill/includes/modules/Hosting/clouduxe';
        $p = $this->provisioner($api);
        try {
            $p->terminate(self::ACCOUNT);
            $this->fail('expected a pause');
        } catch (ModuleException $e) {
            $this->assertSame('cx_panel_moved', $e->errorCode);
            $this->assertStringContainsString('Confirm panel moved', $e->getMessage());
        }
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertSame(strtolower(self::ADDRESS), $this->panel->address);
        $this->assertTrue($p->view(self::ACCOUNT, self::VARS)['ready'], 'reading still works');

        // A confirmation naming another address records nothing.
        $this->confirm = 'staging3:/srv/hostbill/includes/modules/Hosting/clouduxe';
        try {
            $this->provisioner($api)->terminate(self::ACCOUNT);
            $this->fail('expected a pause');
        } catch (ModuleException $e) {
            $this->assertSame('cx_panel_moved', $e->errorCode);
        }

        // The admin confirms this address: it is recorded and changes run again.
        $this->confirm = $this->address;
        $this->provisioner($api)->terminate(self::ACCOUNT);
        $this->assertCount(1, $api->callsTo('terminate'));
        $this->assertSame(strtolower($this->address), $this->panel->address);
    }

    public function testAnEmptyAddressPausesEveryChangeAndRecordsNothing(): void
    {
        $this->linked();
        $this->address = '';
        $this->confirm = '';
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'terminate' => Fixtures::action('terminate'), 'updateService' => Fixtures::service([], $this->ref()), 'power' => Fixtures::action('power_off')]);
        $p = $this->provisioner($api);
        foreach ([fn () => $p->terminate(self::ACCOUNT), fn () => $p->suspend(self::ACCOUNT)] as $call) {
            try {
                $call();
                $this->fail('expected a pause');
            } catch (ModuleException $e) {
                $this->assertSame('cx_panel_moved', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $this->panel->recorded, 'an empty address is never recorded');
        $this->assertTrue($p->view(self::ACCOUNT, self::VARS)['ready'], 'reading still works');

        // With an address, the same call runs.
        $this->address = self::ADDRESS;
        $this->provisioner($api)->terminate(self::ACCOUNT);
        $this->assertCount(1, $api->callsTo('terminate'));
    }

    public function testTheModuleAddressIsWhereItRunsAndEmptyWithoutAHostName(): void
    {
        $dir = '/var/www/hostbill/includes/modules/Hosting/clouduxe';
        $here = PanelAddress::local($dir, 'web1');
        $this->assertStringStartsWith('web1:' . $dir, $here);
        // A database copy restored on another machine or into another folder is another address.
        $this->assertNotSame($here, PanelAddress::local($dir, 'staging'));
        $this->assertNotSame($here, PanelAddress::local('/var/www/hostbill-copy/includes/modules/Hosting/clouduxe', 'web1'));
        $this->assertSame('', PanelAddress::local($dir, ''), 'no host name: no address, so changes pause');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The account HostBill loaded the module for: both directions

    public function testTheDomainsMustAgreeBeforeAnything(): void
    {
        $p = $this->provisioner($this->orderApi());
        $ref = $this->ref()->reference();
        $this->assertSame($ref, $p->checkAccount(self::ACCOUNT, 'Node1.Acme.Example.', 'node1.acme.example', $ref, false), 'case and a trailing dot do not matter');
        foreach ([
            ['node1.acme.example', 'node2.acme.example'],
            ['', 'node1.acme.example'],
            ['node1.acme.example', ''],
            [null, 'node1.acme.example'],
            ['node1.acme.example', false],
            [['node1.acme.example'], 'node1.acme.example'],
        ] as [$fromAccount, $fromDetails]) {
            try {
                $p->checkAccount(self::ACCOUNT, $fromAccount, $fromDetails, $ref, false);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('account_mismatch', $e->errorCode);
                $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $e->customerMessage);
            }
        }
        // Missing domains refuse a Create too.
        try {
            $p->checkAccount(self::ACCOUNT, null, null, '', true);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('account_mismatch', $e->errorCode);
        }
    }

    public function testCreatePinsTheReferenceAndLaterCallsNeedIt(): void
    {
        $p = $this->provisioner($this->orderApi());
        $ref = $this->ref()->reference();
        $this->assertSame('hostbill:abc123def456:9031', $ref);

        // Create: an empty field passes and gets this account's reference; the same reference passes again.
        $this->assertSame($ref, $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', null, true));
        $this->assertSame($ref, $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', false, true));
        $this->assertSame($ref, $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', $ref, true));
        // A later call with the pinned reference passes.
        $this->assertSame($ref, $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', $ref, false));

        // Missing after Create: refused.
        foreach (['', null, false] as $stored) {
            try {
                $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', $stored, false);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('account_unpinned', $e->errorCode);
            }
        }
        // Another account's reference (HostBill loaded the module with the wrong id): refused, Create included.
        $other = $this->ref(9032)->reference();
        foreach ([false, true] as $creating) {
            try {
                $p->checkAccount(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', $other, $creating);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('account_mismatch', $e->errorCode);
                $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $e->customerMessage);
            }
        }
        try {
            $p->checkAccount(0, 'node1.acme.example', 'node1.acme.example', $ref, false);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('account_id_missing', $e->errorCode);
        }
    }

    public function testTheAccountCheckReadsAndSendsNothing(): void
    {
        $api = $this->orderApi();
        $p = $this->provisioner($api);
        foreach ([['a.example', 'b.example', ''], ['a.example', 'a.example', 'hostbill:abc123def456:1']] as [$from, $field, $stored]) {
            try {
                $p->checkAccount(self::ACCOUNT, $from, $field, $stored, false);
            } catch (ModuleException) {
            }
        }
        $this->assertSame([], $api->calls);
        $this->assertSame([], $this->store->rows);
        $this->assertSame([], $this->panel->recorded);
    }

    public function testTheCustomerViewIsShownOnlyForThePinnedAccount(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'getUsage' => ['inboundBytes' => 0, 'outboundBytes' => 0, 'allowanceBytes' => null, 'periodEnd' => '2026-12-31']]);
        $p = $this->provisioner($api);
        $ref = $this->ref()->reference();
        foreach ([['node1.acme.example', 'node2.acme.example', $ref], ['node1.acme.example', 'node1.acme.example', ''], ['node1.acme.example', 'node1.acme.example', $this->ref(9032)->reference()]] as [$from, $field, $stored]) {
            $view = $p->customerView(self::ACCOUNT, $from, $field, $stored, self::VARS);
            $this->assertFalse($view['ready']);
            $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $view['message']);
            $this->assertSame([], $view['fields']);
        }
        $this->assertSame([], $api->calls, 'nothing is read for an account the module cannot confirm');
        $this->assertTrue($p->customerView(self::ACCOUNT, 'node1.acme.example', 'node1.acme.example', $ref, self::VARS)['ready']);
        $this->assertNotSame([], $api->calls);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Storage, views and logs

    public function testTheStorageRefusesWithoutAPdoConnection(): void
    {
        foreach ([null, new \stdClass(), 'mysql://x'] as $db) {
            try {
                HostbillStorage::connect($db);
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame(ModuleException::FINAL, $e->retry);
                $this->assertStringContainsString('no database connection', $e->getMessage());
            }
        }
    }

    public function testOnlyTestConnectionMakesTheTablesAndNeverInsideATransaction(): void
    {
        // A lifecycle call on a database without the tables: refused, nothing made.
        $pdo = new SqlitePdo();
        $storage = HostbillStorage::connect($pdo);
        foreach ([fn () => $storage->load($this->ref()), fn () => $storage->save($this->ref(), new LinkState()), fn () => $storage->installId(), fn () => $storage->recordPanelAddress('x')] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame(ModuleException::FINAL, $e->retry);
                $this->assertStringContainsString('Run Test Connection', $e->getMessage());
            }
        }
        // Test Connection inside an open transaction: refused too, and the transaction is left open.
        $pdo->beginTransaction();
        try {
            HostbillStorage::connect($pdo, true)->installId();
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('Run Test Connection', $e->getMessage());
        }
        $this->assertTrue($pdo->inTransaction());
        $pdo->rollBack();
        $this->assertSame([], $pdo->creates);
        $this->assertFalse($storage->tablesExist());

        // Test Connection outside a transaction makes them; then lifecycle calls work and make nothing more.
        $id = HostbillStorage::connect($pdo, true)->installId();
        $this->assertCount(2, $pdo->creates);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{12}\z/', $id);
        $storage = HostbillStorage::connect($pdo);
        $this->assertSame($id, $storage->installId(), 'the install id is made once');
        $state = $storage->load($this->ref());
        $state->serviceId = Fixtures::SERVICE_ID;
        $storage->save($this->ref(), $state);
        $this->assertSame(Fixtures::SERVICE_ID, $storage->load($this->ref())->serviceId);
        $storage->recordPanelAddress('web1:/a');
        $storage->recordPanelAddress('web1:/b');
        $this->assertSame('web1:/b', $storage->panelAddress());
        $this->assertCount(2, $pdo->creates);

        // Tables made by an earlier request (another process) are found from information_schema, with no CREATE, even
        // inside HostBill's transaction.
        $other = new SqlitePdo();
        $other->exec('CREATE TABLE `hb_clouduxe_links` (`account_id` INT NOT NULL PRIMARY KEY, `state` TEXT NOT NULL, `updated_at` DATETIME NULL)');
        $other->exec('CREATE TABLE `hb_clouduxe_settings` (`name` VARCHAR(64) NOT NULL PRIMARY KEY, `value` VARCHAR(255) NOT NULL)');
        $other->beginTransaction();
        $state = HostbillStorage::connect($other)->load($this->ref());
        $this->assertNull($state->serviceId);
        $state->serviceId = Fixtures::SERVICE_ID;
        HostbillStorage::connect($other)->save($this->ref(), $state);
        $this->assertTrue($other->inTransaction(), 'inside HostBill\'s transaction the module neither commits nor ends it');
        $other->commit();
        $this->assertSame(Fixtures::SERVICE_ID, HostbillStorage::connect($other)->load($this->ref())->serviceId);
        $this->assertSame([], $other->creates);
    }

    public function testTheCustomerViewIsReadOnlyAndHasNoClouduxeIds(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => Fixtures::service([], $this->ref()), 'getUsage' => ['inboundBytes' => 1073741824, 'outboundBytes' => 0, 'allowanceBytes' => null, 'periodEnd' => '2026-12-31']]);
        $view = $this->provisioner($api)->view(self::ACCOUNT, self::VARS);
        $this->assertTrue($view['ready']);
        $this->assertArrayNotHasKey('canPower', $view);
        $this->assertArrayNotHasKey('Clouduxe service id', $view['fields']);
        $this->assertSame('1.0 GB', $view['usage']['used']);
        $this->assertSame(['getService', 'getUsage'], array_values(array_unique(array_column($api->calls, 'op'))));
    }

    public function testAViewNeverThrowsAndShowsOnlySafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => FakeGateway::fail('getService', 'token_revoked', 401, 'authentication_error')]);
        $view = $this->provisioner($api)->view(self::ACCOUNT, self::VARS);
        $this->assertFalse($view['ready']);
        $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $view['message']);
        $this->assertFalse($this->panel->logs[0]['success']);
    }

    public function testTheApiTokenNeverReachesTheLog(): void
    {
        $this->provisioner(new FakeGateway())->log('create', self::ACCOUNT, 'failed with cxk_live_abcdef123', false);
        $this->assertStringNotContainsString('abcdef123', $this->panel->logs[0]['message']);
    }
}
