<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\DeadlineGateway;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\IdempotencyKey;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OptionChoice;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\ServiceView;
use Clouduxe\BillingModules\Core\SshKeys;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

/** Lost answers, unfinished power-offs, concurrent saves, repeated plan changes, copies of a panel and form posts. */
final class SafetyTest extends TestCase
{
    private MemoryLinkStore $store;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->store = new MemoryLinkStore();
    }

    private function manager(FakeGateway $api, ?\Closure $guard = null, int $wait = 20): ServiceManager
    {
        return new ServiceManager($api, $this->store, $guard, $wait, function (int $s): void {
            $this->now += $s;
        }, fn (): float => $this->now);
    }

    private function gateway(array $answers = []): FakeGateway
    {
        return new FakeGateway($answers + [
            'getService' => Fixtures::service(),
            'updateService' => Fixtures::service(),
            'power' => fn (string $id, string $action): array => Fixtures::action($action, 'queued'),
            'getAction' => Fixtures::action('poweroff', 'succeeded'),
            'terminate' => Fixtures::action('terminate'),
            'listServicesByReference' => [],
            'listOrdersByReference' => [],
        ]);
    }

    private function linked(): void
    {
        $this->store->put(Fixtures::ref(), new LinkState(null, Fixtures::SERVICE_ID));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A create answer that never arrived

    public function testTerminateOfAnUnlinkedServiceFindsAndTerminatesTheServerOrderedForIt(): void
    {
        $api = $this->gateway(['listServicesByReference' => [Fixtures::service()]]);
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertCount(1, $api->callsTo('terminate'));
        $this->assertSame(Fixtures::SERVICE_ID, $api->callsTo('terminate')[0]['args'][0]);
        $this->assertStringContainsString('Terminated on Clouduxe', $out->adminMessage);
    }

    public function testTerminateIgnoresAServiceWithTheReferenceButAnotherPanelsMetadata(): void
    {
        $other = Fixtures::service(['metadata' => ['panel' => 'whmcs', 'panelInstall' => 'zzzz9999', 'panelServiceId' => '18342']]);
        $api = $this->gateway(['listServicesByReference' => [$other]]);
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertSame([], $api->callsTo('terminate'));
        $this->assertStringContainsString('Nothing to terminate', $out->adminMessage);
    }

    public function testTerminateOfAnUnlinkedServiceWhoseOrderIsStillOpenFailsForLater(): void
    {
        $api = $this->gateway(['listOrdersByReference' => [Fixtures::order('paid', null)], 'getOrder' => Fixtures::order('paid', null)]);
        try {
            $this->manager($api)->terminate(Fixtures::ref());
            $this->fail('expected a failure');
        } catch (ModuleException $e) {
            $this->assertSame('service_not_ready', $e->errorCode);
            $this->assertSame(ModuleException::LATER, $e->retry);
        }
        $this->assertSame(Fixtures::ORDER_ID, $this->store->load(Fixtures::ref())->orderId, 'the order is tied, so the next run finds it');
    }

    public function testSuspendAndUnsuspendOfSomethingClouduxeNeverHadPass(): void
    {
        $api = $this->gateway();
        $out = $this->manager($api)->suspend(Fixtures::ref());
        $this->assertStringContainsString('in your panel only', $out->adminMessage);
        $out = $this->manager($api)->unsuspend(Fixtures::ref(), []);
        $this->assertStringContainsString('in your panel only', $out->adminMessage);
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $api->callsTo('power'));
    }

    public function testSuspendOfAnUnlinkedServiceAdoptsAndSuspendsIt(): void
    {
        $api = $this->gateway(['listServicesByReference' => [Fixtures::service()]]);
        $this->manager($api)->suspend(Fixtures::ref());
        $this->assertCount(1, $api->callsTo('updateService'));
        $this->assertSame('poweroff', $api->callsTo('power')[0]['args'][1]);
    }

    public function testDetailsOfAnUnlinkedServiceAdoptsIt(): void
    {
        $api = $this->gateway(['listServicesByReference' => [Fixtures::service()]]);
        $view = $this->manager($api)->details(Fixtures::ref());
        $this->assertSame('203.0.113.10', $view?->primaryIpv4());
        $this->assertSame(Fixtures::SERVICE_ID, $this->store->load(Fixtures::ref())->serviceId);
    }

    public function testCreateBuildsTheSpecOnlyWhenItReallyOrders(): void
    {
        $this->linked();
        $built = 0;
        $spec = function () use (&$built): OrderSpec {
            $built++;
            throw ModuleException::refused('origin gone', 'x', 'origin_not_yours');
        };
        $out = $this->manager($this->gateway())->create(Fixtures::ref(), $spec);
        $this->assertSame(0, $built, 'a re-run create on a linked service never re-checks the order form');
        $this->assertStringContainsString('already tied', $out->adminMessage);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Termination answers

    public function testTerminateTreatsServiceEndedAsDone(): void
    {
        $this->linked();
        $api = $this->gateway(['terminate' => FakeGateway::fail('terminate', 'service_ended', 409)]);
        $out = $this->manager($api)->terminate(Fixtures::ref());
        $this->assertStringContainsString('Already ended', $out->adminMessage);
        $this->assertSame(1, $this->store->load(Fixtures::ref())->generation('create'));
    }

    public function testTerminateOfALockedServiceSaysWhyAndAsksToRunItLater(): void
    {
        $this->linked();
        $api = $this->gateway(['terminate' => FakeGateway::fail('terminate', 'service_locked', 423)]);
        try {
            $this->manager($api)->terminate(Fixtures::ref());
            $this->fail('expected a failure');
        } catch (ModuleException $e) {
            $this->assertSame('service_locked', $e->errorCode);
            $this->assertSame(ModuleException::LATER, $e->retry);
            $this->assertStringContainsString('overdue Clouduxe invoice', $e->getMessage());
            $this->assertStringContainsString('run Terminate again', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Suspend waits for the power-off

    public function testSuspendWaitsForThePowerOffToSucceed(): void
    {
        $this->linked();
        $api = $this->gateway(['getAction#seq' => [Fixtures::action('poweroff', 'running'), Fixtures::action('poweroff', 'succeeded')]]);
        $out = $this->manager($api)->suspend(Fixtures::ref());
        $this->assertCount(2, $api->callsTo('getAction'));
        $this->assertStringContainsString('powered off', $out->adminMessage);
    }

    public function testSuspendFailsWhenThePowerOffFails(): void
    {
        $this->linked();
        foreach (['failed', 'unknown'] as $status) {
            $api = $this->gateway(['getAction' => Fixtures::action('poweroff', $status)]);
            try {
                $this->manager($api)->suspend(Fixtures::ref());
                $this->fail('expected a failure');
            } catch (ModuleException $e) {
                $this->assertSame('cx_suspend_failed', $e->errorCode);
                $this->assertSame(ModuleException::LATER, $e->retry);
                $this->assertStringContainsString('may still be running', $e->getMessage());
            }
        }
    }

    public function testSuspendReportsPendingWhenThePowerOffOutlastsTheWait(): void
    {
        $this->linked();
        $api = $this->gateway(['getAction' => Fixtures::action('poweroff', 'running')]);
        try {
            $this->manager($api, null, 10)->suspend(Fixtures::ref());
            $this->fail('expected a failure');
        } catch (ModuleException $e) {
            $this->assertSame('cx_suspend_pending', $e->errorCode);
        }
        $this->assertGreaterThanOrEqual(1010.0, $this->now, 'it waited the whole budget');
        $this->assertLessThanOrEqual(1012.0, $this->now, 'and no longer');
    }

    public function testSuspendOfAServerStillBeingBuiltFailsForLater(): void
    {
        $this->linked();
        $api = $this->gateway(['getService' => Fixtures::service(['status' => 'provisioning'])]);
        try {
            $this->manager($api)->suspend(Fixtures::ref());
            $this->fail('expected a failure');
        } catch (ModuleException $e) {
            $this->assertSame(ModuleException::LATER, $e->retry);
            $this->assertStringContainsString('still being built', $e->getMessage());
        }
        $this->assertTrue($this->store->load(Fixtures::ref())->panelSuspended, 'the mark is set, so the customer cannot act meanwhile');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Two copies of one state

    public function testAConcurrentSaveNeverLosesAGeneration(): void
    {
        $this->linked();
        $stale = $this->store->load(Fixtures::ref());
        $api = $this->gateway();
        $this->manager($api)->suspend(Fixtures::ref());
        $this->assertSame(1, $this->store->load(Fixtures::ref())->generation('suspend-power'));

        // A page that loaded the state before the suspend saves its own change afterwards.
        $stale->planRequested = 'vps-nvme-8-mumbai';
        $this->store->save(Fixtures::ref(), $stale);
        $after = $this->store->load(Fixtures::ref());
        $this->assertSame(1, $after->generation('suspend-power'), 'the suspend\'s generation survives the stale save');
        $this->assertSame(1, $after->generation('suspend-mark'));
        $this->assertTrue($after->panelSuspended, 'a field the stale copy never touched keeps the stored value');
        $this->assertSame('vps-nvme-8-mumbai', $after->planRequested, 'and the stale copy keeps its own change');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Plan changes

    public function testAPlanChangeAlreadyRequestedIsNotSentAgain(): void
    {
        $this->linked();
        $api = $this->gateway([
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change', 'running', 'a1a1a1a1-0000-4000-8000-000000000001'),
            'getAction' => Fixtures::action('plan_change', 'succeeded'),
        ]);
        $m = $this->manager($api);
        $m->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $out = $m->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $this->assertCount(1, $api->callsTo('changePlan'));
        $this->assertStringContainsString('already requested', $out->adminMessage);

        // Once the live plan is the new one, the request is cleared.
        $api2 = $this->gateway(['getService' => Fixtures::service(['planId' => 'vps-nvme-8-mumbai'])]);
        $this->manager($api2)->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $this->assertNull($this->store->load(Fixtures::ref())->planRequested);
    }

    public function testAPlanChangeThatFailedOnClouduxeIsSentAgain(): void
    {
        $this->linked();
        $api = $this->gateway([
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
            'getAction' => Fixtures::action('plan_change', 'failed'),
        ]);
        $m = $this->manager($api);
        $m->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $m->changePlan(Fixtures::ref(), 'vps-nvme-8-mumbai', []);
        $this->assertCount(2, $api->callsTo('changePlan'));
        $keys = $api->keysFor('changePlan');
        $this->assertNotSame($keys[0], $keys[1]);
    }

    public function testPlanIdsThatDifferOnlyInPunctuationGetDifferentKeys(): void
    {
        $this->linked();
        $api = $this->gateway(['listPlanOptions' => [['planId' => 'a.b'], ['planId' => 'a-b']], 'changePlan' => Fixtures::action('plan_change')]);
        $m = $this->manager($api);
        $m->changePlan(Fixtures::ref(), 'a.b', []);
        $m->changePlan(Fixtures::ref(), 'a-b', []);
        [$k1, $k2] = $api->keysFor('changePlan');
        $this->assertNotSame(substr($k1, 0, -3), substr($k2, 0, -3));
        $this->assertTrue(IdempotencyKey::isValid($k1));
    }

    public function testCheckPlanChangeAnswersBeforeAPanelSwitchesTheProduct(): void
    {
        $this->linked();
        $api = $this->gateway(['listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']]]);
        $m = $this->manager($api);
        $this->assertNull($m->checkPlanChange(Fixtures::ref(), 'vps-nvme-8-mumbai'));
        $this->assertNull($m->checkPlanChange(Fixtures::ref(), 'vps-nvme-4-mumbai'), 'no change at all is fine');
        $this->assertStringContainsString('only upgrades', (string) $m->checkPlanChange(Fixtures::ref(), 'vps-nvme-2-mumbai'));
        $this->assertNull($m->checkPlanChange(new PanelRef('whmcs', 'a1b2c3d4', 999, 77), 'vps-nvme-2-mumbai'), 'a service never linked is not checked');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A proxy's origin, checked again later

    public function testUnsuspendOfAProxyWhoseOriginServerIsGoneIsRefused(): void
    {
        $proxyRef = Fixtures::ref(500);
        $vpsRef = Fixtures::ref(501);
        $this->store->put($proxyRef, new LinkState(null, 'p-1', null, true, [], null, null, '203.0.113.10', 27015));
        $this->store->put($vpsRef, new LinkState(null, 'v-1'));
        $proxy = Fixtures::service(['id' => 'p-1', 'type' => 'proxy', 'server' => null, 'metadata' => $proxyRef->metadata() + ['panelSuspended' => '1']], $proxyRef);
        $vpsNewIp = Fixtures::service(['id' => 'v-1', 'server' => ['ipv4' => ['198.51.100.7']] + Fixtures::service()['server']], $vpsRef);
        $api = $this->gateway(['getService' => fn (string $id): array => $id === 'p-1' ? $proxy : $vpsNewIp]);
        try {
            $this->manager($api)->unsuspend($proxyRef, [$vpsRef]);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
            $this->assertStringContainsString('Kept suspended', $e->getMessage());
        }
        $this->assertSame([], $api->callsTo('updateService'));

        // With the origin still the customer's own (even while Clouduxe holds that server suspended), it unsuspends.
        $vpsSuspended = Fixtures::service(['id' => 'v-1', 'status' => 'suspended'], $vpsRef);
        $api2 = $this->gateway(['getService' => fn (string $id): array => $id === 'p-1' ? $proxy : $vpsSuspended]);
        $this->manager($api2)->unsuspend($proxyRef, [$vpsRef]);
        $this->assertCount(1, $api2->callsTo('updateService'));
    }

    public function testTheOriginRecheckFailsClosed(): void
    {
        $proxyRef = Fixtures::ref(510);
        $this->store->put($proxyRef, new LinkState(null, 'p-2', null, false, [], null, null, '203.0.113.10', 27015));
        $proxy = Fixtures::service(['id' => 'p-2', 'type' => 'proxy', 'server' => null, 'planId' => 'proxy-1'], $proxyRef);
        $api = $this->gateway(['getService' => $proxy, 'listPlanOptions' => [['planId' => 'proxy-2']], 'changePlan' => Fixtures::action('plan_change')]);
        $m = $this->manager($api);

        // The customer's services are a required argument: leaving them out fails at the type check.
        foreach ([fn () => $m->unsuspend($proxyRef), fn () => $m->changePlan($proxyRef, 'proxy-2')] as $call) {
            try {
                $call();
                $this->fail('expected an ArgumentCountError');
            } catch (\ArgumentCountError) {
            }
        }

        // An empty list (no server of this customer holds the origin) refuses.
        try {
            $m->changePlan($proxyRef, 'proxy-2', []);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
        }

        // And the internal check refuses a null list for a proxy with an origin, never skipping it.
        $check = new \ReflectionMethod(ServiceManager::class, 'recheckOrigin');
        try {
            $check->invoke($m, $this->store->load($proxyRef), $proxy, null, 'Plan not changed');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_unchecked', $e->errorCode);
        }
        // A server (not a proxy) has nothing to check, with or without the list.
        $check->invoke($m, new LinkState(null, 'x'), Fixtures::service(), null, 'x');
        $this->assertSame([], $api->callsTo('changePlan'));
    }

    public function testOwnOriginSkipsAServiceOnAnotherClouduxeAccount(): void
    {
        $a = Fixtures::ref(601);
        $b = Fixtures::ref(602);
        $this->store->put($a, new LinkState(null, 'elsewhere'));
        $this->store->put($b, new LinkState(null, 'mine'));
        $api = $this->gateway(['getService' => fn (string $id) => $id === 'elsewhere' ? FakeGateway::fail('getService', 'not_found', 404) : Fixtures::service(['id' => 'mine'], $b)]);
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 25565], $this->manager($api)->ownOrigin([$a, $b], '203.0.113.10', '25565'));
    }

    public function testACreatedProxyRemembersItsOrigin(): void
    {
        $ref = Fixtures::ref(700);
        $api = $this->gateway(['createOrder' => Fixtures::order('paid', 'p-9', $ref)]);
        $spec = new OrderSpec(planId: 'proxy-game-1', billingCycleMonths: 1, profile: 'game', ports: [['protocol' => 'udp', 'portStart' => 27015, 'portEnd' => 27015]], origin: ['ip' => '203.0.113.10', 'port' => 27015]);
        $this->manager($api)->create($ref, $spec);
        $state = $this->store->load($ref);
        $this->assertSame('203.0.113.10', $state->originIp);
        $this->assertSame(27015, $state->originPort);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // A copy of the panel

    public function testTheWriteGuardStopsEveryChangeButNoRead(): void
    {
        $this->linked();
        $api = $this->gateway();
        $guard = static function (): void {
            throw ModuleException::refused('paused', 'x', 'cx_panel_moved');
        };
        $m = $this->manager($api, $guard);
        $this->assertNotNull($m->details(Fixtures::ref()));
        foreach (['suspend', 'terminate'] as $op) {
            try {
                $m->{$op}(Fixtures::ref());
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame('cx_panel_moved', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $api->callsTo('terminate'));
    }

    public function testPanelAddressRecordsFirstThenRefusesAnotherAddress(): void
    {
        $stored = null;
        $record = function (string $a) use (&$stored): void {
            $stored = $a;
        };
        PanelAddress::guard(null, 'https://Billing.Example.com/', $record, 'x');
        $this->assertSame('billing.example.com', $stored);
        PanelAddress::guard($stored, 'http://www.billing.example.com', $record, 'x');
        PanelAddress::guard($stored, '', $record, 'x');
        $this->expectException(ModuleException::class);
        PanelAddress::guard($stored, 'https://staging.example.com', $record, 'x');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Time limits, settings and form tokens

    public function testTheDeadlineGatewayStartsNoCallOnceTimeIsUp(): void
    {
        $now = 0.0;
        $inner = new FakeGateway(['getService' => Fixtures::service()]);
        $g = new DeadlineGateway($inner, 60, function () use (&$now): float {
            return $now;
        });
        $g->getService('x');
        $now = 61.0;
        try {
            $g->createOrder([], 'k');
            $this->fail('expected a failure');
        } catch (ApiFailure $f) {
            $this->assertSame(ApiFailure::DEADLINE, $f->errorCode);
            $this->assertSame(ModuleException::UNKNOWN, ErrorCatalog::fromFailure($f)->retry);
        }
        $this->assertSame([], $inner->callsTo('createOrder'));
    }

    public function testSshKeySetting(): void
    {
        $this->assertSame([], SshKeys::parse(''));
        $this->assertSame(['0b5e2c4a-8f1d-4e3b-9a6c-7d2f1e0b3c4a', '1c6f3d5b-9a2e-4f4c-8b7d-8e3a2f1c4d5b'], SshKeys::parse("0B5E2C4A-8F1D-4E3B-9A6C-7D2F1E0B3C4A,\n1c6f3d5b-9a2e-4f4c-8b7d-8e3a2f1c4d5b 0b5e2c4a-8f1d-4e3b-9a6c-7d2f1e0b3c4a"));
        $this->assertFalse(SshKeys::isSet('my-laptop-key'));
        $this->expectException(ModuleException::class);
        SshKeys::parse('ssh-ed25519 AAAA');
    }

    public function testParameterMissingOnAKeylessReinstallNamesTheSetting(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('reinstall', 'parameter_missing', 'invalid_request_error', 400, 'r1', null, 'sshKeyIds'));
        $this->assertStringContainsString('SSH key ids', $e->getMessage());
        $this->assertStringNotContainsString('Check the product settings.', $e->getMessage());
    }

    public function testScopeMissingNamesNoScopeForCallsThatNeedNone(): void
    {
        $e = ErrorCatalog::fromFailure(new ApiFailure('listPlans', 'scope_missing', 'permission_error', 403));
        $this->assertStringNotContainsString('orders:read', $e->getMessage());
    }

    public function testOptionChoiceTakesOnlyTheDefaultOrTheAllowList(): void
    {
        $this->assertSame('vps-4', OptionChoice::pick(null, 'vps-4', '', 'plan'));
        $this->assertSame('vps-4', OptionChoice::pick('vps-4', 'vps-4', '', 'plan'));
        $this->assertSame('vps-8', OptionChoice::pick('vps-8', 'vps-4', "vps-8, vps-16", 'plan'));
        try {
            OptionChoice::pick('dedicated-1', 'vps-4', 'vps-8, vps-16', 'plan');
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('cx_option_not_allowed', $e->errorCode);
        }
    }

    public function testFormTokens(): void
    {
        $secret = FormToken::newSecret();
        $t = FormToken::make($secret, 'sess1', 'whmcs:42');
        $this->assertTrue(FormToken::verify($secret, 'sess1', 'whmcs:42', $t));
        $this->assertFalse(FormToken::verify($secret, 'sess2', 'whmcs:42', $t), 'another session');
        $this->assertFalse(FormToken::verify($secret, 'sess1', 'whmcs:43', $t), 'another service');
        $this->assertFalse(FormToken::verify($secret, '', 'whmcs:42', $t), 'no session');
        $this->assertFalse(FormToken::verify($secret, 'sess1', 'whmcs:42', null));
    }

    public function testTestConnectionSaysAnOwnerTokenIsNeeded(): void
    {
        $api = new FakeGateway(['currentToken' => ['scopes' => ServiceManager::REQUIRED_SCOPES]]);
        $this->assertStringContainsString('account owner', $this->manager($api)->testConnection()->adminMessage);
    }

    public function testTheLocalAddressNamesTheHostAndFolderAndSurvivesNormalize(): void
    {
        $a = PanelAddress::local('/srv/panel/modules/clouduxe');
        $this->assertSame($a, PanelAddress::local('/srv/panel/modules/clouduxe'), 'the same machine and folder give the same address');
        $this->assertNotSame($a, PanelAddress::local('/srv/panel2/modules/clouduxe'), 'another folder is another address');
        $this->assertStringStartsWith(strtolower((string) php_uname('n')) . ':/srv/panel/modules/clouduxe', $a);
        $this->assertSame(strtolower($a), PanelAddress::normalize($a), 'nothing in it is dropped by normalize()');
        $this->assertNotSame(
            PanelAddress::local('/srv/panel/modules/clouduxe', 'web1'),
            PanelAddress::local('/srv/panel/modules/clouduxe', 'web2'),
            'another host name is another address',
        );
        $this->assertSame('', PanelAddress::local('/srv/panel/modules/clouduxe', ''), 'no host name gives no address, which pauses changes');
        $this->assertSame('', PanelAddress::local('/srv/panel/modules/clouduxe', '   '));
        $this->assertSame('', PanelAddress::local('', 'web1'), 'no folder gives no address');
    }

    public function testASuspensionIsUnconfirmedUntilTheServerIsStopped(): void
    {
        $link = new LinkState(null, Fixtures::SERVICE_ID, null, true);
        $running = ServiceView::fromService(Fixtures::service(), $link);
        $this->assertTrue($running->suspendUnconfirmed());
        $this->assertTrue($running->canForcePowerOff());
        $stopped = ServiceView::fromService(Fixtures::service(['server' => ['powerState' => 'stopped'] + Fixtures::service()['server']]), $link);
        $this->assertFalse($stopped->suspendUnconfirmed());
        $building = ServiceView::fromService(Fixtures::service(['status' => 'provisioning']), $link);
        $this->assertTrue($building->suspendUnconfirmed(), 'a server still being built may come up running');
        $this->assertFalse($building->canForcePowerOff(), 'but it cannot be powered off yet');
        $notMarked = ServiceView::fromService(Fixtures::service(), new LinkState(null, Fixtures::SERVICE_ID));
        $this->assertFalse($notMarked->suspendUnconfirmed());
        $proxy = ServiceView::fromService(Fixtures::service(['type' => 'proxy', 'server' => null]), $link);
        $this->assertFalse($proxy->suspendUnconfirmed(), 'a proxy has no power state');
        $heldByClouduxe = ServiceView::fromService(Fixtures::service(['status' => 'suspended']), $link);
        $this->assertFalse($heldByClouduxe->suspendUnconfirmed());

        // The admin view says which: an unconfirmed suspension never claims the server is off.
        $this->assertStringContainsString('not confirmed stopped', $running->adminFields()['Panel suspension']);
        $this->assertStringNotContainsString('powered off,', $running->adminFields()['Panel suspension']);
        $this->assertStringContainsString('powered off', $stopped->adminFields()['Panel suspension']);
        $this->assertStringNotContainsString('not confirmed', $stopped->adminFields()['Panel suspension']);
    }

    public function testPlanTypeIsReadFromThePlanAndNullWhenMissing(): void
    {
        $api = new FakeGateway(['getPlan' => fn (string $id): array => match ($id) {
            'proxy-game' => ['object' => 'plan', 'id' => $id, 'type' => 'proxy'],
            'odd' => ['object' => 'plan', 'id' => $id, 'type' => ''],
            default => ['object' => 'plan', 'id' => $id],
        }]);
        $m = $this->manager($api);
        $this->assertSame('proxy', $m->planType('proxy-game'));
        $this->assertNull($m->planType('odd'));
        $this->assertNull($m->planType('vps-nvme-4-mumbai'));
    }
}
