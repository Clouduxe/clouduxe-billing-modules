<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use Clouduxe\BillingModules\Whmcs\Module;
use PHPUnit\Framework\TestCase;

final class ModuleTest extends TestCase
{
    private const TOKEN = 'cxk_live_secretvalue0123456789';
    private const INSTALL = 'abc123def456';

    private FakePanel $panel;
    private MemoryLinkStore $store;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        $this->store = new MemoryLinkStore();
    }

    private function module(FakeGateway $api): Module
    {
        return new Module(new ServiceManager($api, $this->store), $this->panel, self::INSTALL, self::TOKEN);
    }

    private function params(array $over = []): array
    {
        return array_replace([
            'serviceid' => 18342,
            'userid' => 77,
            'pid' => 3,
            'serverid' => 1,
            'domain' => 'node1.acme.example',
            'serverpassword' => self::TOKEN,
            'configoption1' => 'vps-nvme-4-mumbai',
            'configoption2' => 'ubuntu-24.04',
            'configoption3' => 'match',
            'configoption4' => 'servers.example.net',
            'configoption5' => '',
            'configoption6' => '',
            'configoption7' => '',
            'configoption8' => '',
            'configoptions' => [],
            'customfields' => [],
            'clientsdetails' => ['email' => 'customer@example.com'],
        ], $over);
    }

    private function ref(): PanelRef
    {
        return new PanelRef('whmcs', self::INSTALL, 18342, 77);
    }

    private function linked(): void
    {
        $this->store->put($this->ref(), new LinkState(Fixtures::ORDER_ID, Fixtures::SERVICE_ID));
    }

    private function service(array $over = []): array
    {
        return Fixtures::service($over, $this->ref());
    }

    public function testSpecFromProductSettings(): void
    {
        $this->panel->cycles[18342] = 'Annually';
        $item = $this->module(new FakeGateway())->spec($this->params())->toOrderItem($this->ref());
        $this->assertSame('vps-nvme-4-mumbai', $item['planId']);
        $this->assertSame(12, $item['billingCycleMonths']);
        $this->assertSame('node1.acme.example', $item['hostname']);
        $this->assertSame('ubuntu-24.04', $item['imageId']);
        $this->assertSame('whmcs:abc123def456:18342', $item['reference']);
    }

    public function testConfigurableOptionsOverridePlanAndImage(): void
    {
        $p = $this->params(['configoptions' => ['Plan' => 'vps-nvme-4-singapore', 'Operating System' => 'debian-12'], 'configoption3' => '1', 'domain' => 'node1']);
        $spec = $this->module(new FakeGateway())->spec($p);
        $this->assertSame('vps-nvme-4-singapore', $spec->planId);
        $this->assertSame('debian-12', $spec->imageId);
        $this->assertSame(1, $spec->billingCycleMonths);
        $this->assertSame('srv18342.servers.example.net', $spec->hostname, 'a single-label name falls back to the hostname domain');
    }

    private const OWN_VPS = '11111111-1111-4111-8111-111111111111';
    private const OTHER_VPS = '22222222-2222-4222-8222-222222222222';

    /** Client 77 owns WHMCS service 500 (203.0.113.10); client 88 owns WHMCS service 600 (198.51.100.99). */
    private function proxySetup(): FakeGateway
    {
        $own = new PanelRef('whmcs', self::INSTALL, 500, 77);
        $other = new PanelRef('whmcs', self::INSTALL, 600, 88);
        $this->store->put($own, new LinkState(null, self::OWN_VPS));
        $this->store->put($other, new LinkState(null, self::OTHER_VPS));
        $this->panel->clientServices = [77 => [500, 18342], 88 => [600]];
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

    private function proxyParams(string $ip, string $port = '27015'): array
    {
        return $this->params(['configoption1' => 'proxy-game', 'configoption2' => '', 'configoption5' => 'game', 'configoption6' => 'udp:27015-27030', 'customfields' => ['Origin IP' => $ip, 'Origin Port' => $port]]);
    }

    public function testProxyOriginFromTheClientsOwnServerIsAccepted(): void
    {
        $api = $this->proxySetup();
        $item = $this->module($api)->spec($this->proxyParams('203.0.113.10'))->toOrderItem($this->ref());
        $this->assertSame('game', $item['profile']);
        $this->assertSame([['protocol' => 'udp', 'portStart' => 27015, 'portEnd' => 27030]], $item['ports']);
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 27015], $item['origin']);
        $this->assertArrayNotHasKey('hostname', $item);
        $this->assertArrayNotHasKey('imageId', $item);
    }

    public function testProxyOriginFromAnotherClientsServerIsRefusedAndNothingIsOrdered(): void
    {
        $api = $this->proxySetup();
        $answer = $this->module($api)->create($this->proxyParams('198.51.100.99'));
        $this->assertStringContainsString('not an address of an active server this customer has', $answer);
        $this->assertSame([], $api->callsTo('createOrder'));
        $read = array_map(static fn (array $c): string => $c['args'][0], $api->callsTo('getService'));
        $this->assertNotContains(self::OTHER_VPS, $read, 'another client\'s service is never even read');
    }

    public function testProxyOriginOutsideTheAccountOrWithoutAPortIsRefused(): void
    {
        $api = $this->proxySetup();
        $this->assertStringContainsString('not an address', $this->module($api)->create($this->proxyParams('8.8.8.8')));
        $this->assertStringContainsString('port', $this->module($api)->create($this->proxyParams('203.0.113.10', '')));
        $this->assertSame([], $api->callsTo('createOrder'));
    }

    public function testProxyOrderWithTheClientsOwnOriginIsPlaced(): void
    {
        $api = $this->proxySetup();
        $this->assertSame('success', $this->module($api)->create($this->proxyParams('203.0.113.10')));
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 27015], $api->callsTo('createOrder')[0]['args'][0]['items'][0]['origin']);
    }

    public function testCreateAnswersSuccessAndLogsNoSecrets(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
        $this->assertSame('success', $this->module($api)->create($this->params()));
        $this->assertSame('cxm1.whmcs.abc123def456.18342.create.g0', $api->keysFor('createOrder')[0]);
        $log = $this->panel->logs[0];
        $this->assertSame('CreateAccount', $log['action']);
        $this->assertSame([self::TOKEN], $log['secrets']);
        // `secrets` is the list handed to WHMCS's logModuleCall for masking, so it holds the token by design; check
        // only what is written to the log.
        $written = array_map(static fn (array $l): array => array_diff_key($l, ['secrets' => true]), $this->panel->logs);
        $dump = (string) json_encode($written);
        $this->assertStringNotContainsString('secretvalue', $dump);
        $this->assertStringNotContainsString('customer@example.com', $dump);
    }

    public function testAFailedHookAnswersTheAdminMessage(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => FakeGateway::fail('createOrder', 'insufficient_credit', 402, 'payment_error')]);
        $answer = $this->module($api)->create($this->params());
        $this->assertStringContainsString('wallet credit does not cover this', $answer);
        $this->assertNotSame('success', $answer);
    }

    private const KEY = '0b5e2c4a-8f1d-4e3b-9a6c-7d2f1e0b3c4a';

    /** The module's own form token for service 18342 in the fake panel's session. */
    private function formToken(): string
    {
        return FormToken::make($this->panel->secret, $this->panel->session, 'whmcs:18342');
    }

    public function testCustomerActionsAnswerCustomerSafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(['status' => 'suspended', 'suspensionReason' => 'overdue'])]);
        $answer = $this->module($api)->clientAction($this->params(), 'restart', $this->formToken());
        $this->assertSame(ErrorCatalog::CUSTOMER_SUSPENDED, $answer);
        $this->assertStringNotContainsString('overdue', $answer);
    }

    public function testCustomerActionsNeedTheModulesOwnFormToken(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(), 'power' => Fixtures::action('restart')]);
        $m = $this->module($api);
        foreach ([null, '', 'forged', FormToken::make($this->panel->secret, $this->panel->session, 'whmcs:999')] as $bad) {
            $this->assertStringContainsString('reload the page', $m->clientAction($this->params(), 'restart', $bad));
        }
        $this->panel->session = '';
        $this->assertStringContainsString('reload the page', $m->clientAction($this->params(), 'restart', $this->formToken()), 'no session, no action');
        $this->assertSame([], $api->callsTo('power'));
        $this->panel->session = 'sess-abc';
        $this->assertSame('success', $m->clientAction($this->params(), 'restart', $this->formToken()));
        $this->assertCount(1, $api->callsTo('power'));
    }

    public function testCustomerRebuildIsOffUnlessTheProductAllowsIt(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(), 'resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $m = $this->module($api);
        $this->assertStringContainsString('not available', $m->clientAction($this->params(), 'resetPassword', $this->formToken()));
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $this->assertSame('success', $m->clientAction($this->params(['configoption7' => 'on']), 'resetPassword', $this->formToken()));
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
    }

    public function testReinstallNeedsTheProductsSshKeys(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => $this->service(),
            'listImages' => [['id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux']],
            'reinstall' => Fixtures::action('reinstall'),
            'getUsage' => ['inboundBytes' => 0, 'outboundBytes' => 0, 'allowanceBytes' => null],
        ]);
        $m = $this->module($api);
        $this->assertStringContainsString('SSH key', $m->adminAction($this->params(), 'reinstall'));
        $this->assertStringContainsString('not available', $m->clientAction($this->params(['configoption7' => 'on']), 'reinstall', $this->formToken(), 'ubuntu-24.04'));
        $this->assertSame([], $api->callsTo('reinstall'));
        $cx = $m->clientArea($this->params(['configoption7' => 'on']))['vars']['cx'];
        $this->assertFalse($cx['canReinstall'], 'never offered without keys');
        $this->assertTrue($cx['canResetPassword']);
        $this->assertArrayHasKey('Reinstall', $m->adminTabFields($this->params()));
    }

    public function testAdminReinstallKeepsTheCurrentImage(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => $this->service(),
            'listImages' => [['id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux']],
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $this->assertSame('success', $this->module($api)->adminAction($this->params(['configoption8' => self::KEY]), 'reinstall'));
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'hostname' => 'node1.acme.example', 'sshKeyIds' => [self::KEY]], $api->callsTo('reinstall')[0]['args'][1]);
    }

    public function testChangePackageUsesTheNewPlan(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => $this->service(),
            'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
        $this->assertSame('success', $this->module($api)->changePackage($this->params(['configoption1' => 'vps-nvme-8-mumbai'])));
        $this->assertSame('vps-nvme-8-mumbai', $api->callsTo('changePlan')[0]['args'][1]);
    }

    public function testAnUpgradeClouduxeWouldRefuseIsStoppedAtTheCart(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(), 'listPlanOptions' => [['planId' => 'vps-nvme-8-mumbai']]]);
        $m = $this->module($api);
        $this->assertNull($m->upgradeRefusal($this->params(), 'vps-nvme-8-mumbai'));
        $refusal = $m->upgradeRefusal($this->params(), 'vps-nvme-2-mumbai');
        $this->assertSame('This change is not available for your service. Please contact support.', $refusal);
        $failing = new FakeGateway(['getService' => FakeGateway::fail('getService', 'unavailable', 503)]);
        $this->assertNotNull($this->module($failing)->upgradeRefusal($this->params(), 'vps-nvme-8-mumbai'), 'a change that cannot be checked is not let through');
    }

    /** A proxy (WHMCS 18342, origin recorded at order) whose origin server is WHMCS 500 of the same client. */
    private function proxyWithOrigin(string $vpsIp, bool $vpsSuspendedInWhmcs = false): FakeGateway
    {
        $own = new PanelRef('whmcs', self::INSTALL, 500, 77);
        $this->store->put($own, new LinkState(null, self::OWN_VPS));
        $this->store->put($this->ref(), new LinkState(null, Fixtures::SERVICE_ID, null, true, [], null, null, '203.0.113.10', 27015));
        $this->panel->clientServices = $vpsSuspendedInWhmcs ? [] : [77 => [500]];
        $this->panel->suspendedServices = $vpsSuspendedInWhmcs ? [77 => [500]] : [];
        $proxy = $this->service(['type' => 'proxy', 'server' => null, 'planId' => 'proxy-1', 'metadata' => $this->ref()->metadata() + ['panelSuspended' => '1']]);
        $vps = Fixtures::service(['id' => self::OWN_VPS, 'server' => ['ipv4' => [$vpsIp]] + Fixtures::service()['server']], $own);
        return new FakeGateway([
            'getService' => fn (string $id): array => $id === self::OWN_VPS ? $vps : $proxy,
            'updateService' => $proxy,
            'listPlanOptions' => [['planId' => 'proxy-2']],
            'changePlan' => Fixtures::action('plan_change'),
        ]);
    }

    public function testUnsuspendAndPlanChangeOfAProxyCheckItsOriginAgainstTheClientsServers(): void
    {
        $api = $this->proxyWithOrigin('198.51.100.7');
        $m = $this->module($api);
        $this->assertStringContainsString('no longer an address', $m->unsuspend($this->params()));
        $this->assertStringContainsString('no longer an address', $m->changePackage($this->params(['configoption1' => 'proxy-2'])));
        $this->assertSame([], $api->callsTo('updateService'));
        $this->assertSame([], $api->callsTo('changePlan'));

        $ok = $this->proxyWithOrigin('203.0.113.10', true);
        $m2 = $this->module($ok);
        $this->assertSame('success', $m2->unsuspend($this->params()), 'a server suspended in WHMCS is still the client\'s own');
        $this->assertSame('success', $m2->changePackage($this->params(['configoption1' => 'proxy-2'])));
    }

    public function testAdminTabEscapesAndSyncsAddresses(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(['planName' => '<b>VPS</b>'])]);
        $fields = $this->module($api)->adminTabFields($this->params());
        $this->assertStringContainsString('&lt;b&gt;VPS&lt;/b&gt;', $fields['Clouduxe plan']);
        $this->assertSame('203.0.113.10', $this->panel->addresses[18342]->primaryIpv4());
    }

    public function testClientAreaShowsCustomerFieldsOnly(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(), 'getUsage' => ['inboundBytes' => 1073741824, 'outboundBytes' => 0, 'allowanceBytes' => null, 'periodEnd' => '2026-12-31']]);
        $page = $this->module($api)->clientArea($this->params());
        $this->assertSame('templates/clientarea', $page['templatefile']);
        $cx = $page['vars']['cx'];
        $this->assertTrue($cx['canPower']);
        $this->assertFalse($cx['canReinstall']);
        $this->assertFalse($cx['canResetPassword']);
        $this->assertSame($this->formToken(), $cx['formToken']);
        $this->assertArrayNotHasKey('Clouduxe service id', $cx['fields']);
        $this->assertSame('1.0 GB', $cx['usage']['used']);
        $this->assertSame('Unmetered', $cx['usage']['allowance']);
    }

    public function testUsageUpdateSyncsEveryServiceOnTheServer(): void
    {
        $this->linked();
        $this->panel->onServer = [['id' => 18342, 'userid' => 77], ['id' => 999, 'userid' => 5]];
        $api = new FakeGateway(['getService' => $this->service(), 'getUsage' => ['inboundBytes' => 2097152, 'outboundBytes' => 1048576, 'allowanceBytes' => 1073741824]]);
        $this->module($api)->usageUpdate(['serverid' => 1]);
        $this->assertSame(3145728, $this->panel->usage[18342]->totalBytes());
        $this->assertArrayNotHasKey(999, $this->panel->usage, 'a service never ordered is skipped');
    }

    public function testTestConnection(): void
    {
        $ok = new FakeGateway(['currentToken' => ['scopes' => ServiceManager::REQUIRED_SCOPES, 'livemode' => true]]);
        $this->assertSame(['success' => true, 'error' => ''], $this->module($ok)->testConnection());
        $bad = new FakeGateway(['currentToken' => FakeGateway::fail('currentToken', 'token_revoked', 401, 'authentication_error')]);
        $answer = $this->module($bad)->testConnection();
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('revoked', $answer['error']);
    }

    public function testHookReportsABadTokenWithoutEchoingIt(): void
    {
        $answer = Module::hook(['serverpassword' => 'not-a-token-xyz'], static fn (Module $m): string => 'unreached');
        $this->assertIsString($answer);
        $this->assertStringContainsString('cxk_live_', $answer);
        $this->assertStringNotContainsString('not-a-token-xyz', $answer);
        $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, Module::hook(['serverpassword' => ''], static fn (Module $m): string => 'unreached', true));
    }

    public function testCustomerRebuildFlag(): void
    {
        $this->assertTrue(Module::customerRebuild(['configoption7' => 'on']));
        $this->assertFalse(Module::customerRebuild(['configoption7' => '']));
        $this->assertFalse(Module::isProxy($this->params()));
    }

    public function testModuleExceptionTypeIsStable(): void
    {
        $this->assertSame('final', ModuleException::FINAL);
    }
}
