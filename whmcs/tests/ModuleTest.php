<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\ErrorCatalog;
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

    public function testProxySpecTakesProfilePortsAndOrigin(): void
    {
        $p = $this->params(['configoption1' => 'proxy-game', 'configoption2' => '', 'configoption5' => 'game', 'configoption6' => 'udp:27015-27030', 'customfields' => ['Origin IP' => '198.51.100.7', 'Origin Port' => '27015']]);
        $item = $this->module(new FakeGateway())->spec($p)->toOrderItem($this->ref());
        $this->assertSame('game', $item['profile']);
        $this->assertSame([['protocol' => 'udp', 'portStart' => 27015, 'portEnd' => 27030]], $item['ports']);
        $this->assertSame(['ip' => '198.51.100.7', 'port' => 27015], $item['origin']);
        $this->assertArrayNotHasKey('hostname', $item);
        $this->assertArrayNotHasKey('imageId', $item);
    }

    public function testCreateAnswersSuccessAndLogsNoSecrets(): void
    {
        $api = new FakeGateway(['listServicesByReference' => [], 'listOrdersByReference' => [], 'createOrder' => Fixtures::order('paid', Fixtures::SERVICE_ID, $this->ref())]);
        $this->assertSame('success', $this->module($api)->create($this->params()));
        $this->assertSame('cxm1.whmcs.abc123def456.18342.create.g0', $api->keysFor('createOrder')[0]);
        $log = $this->panel->logs[0];
        $this->assertSame('CreateAccount', $log['action']);
        $this->assertSame([self::TOKEN], $log['secrets']);
        $dump = (string) json_encode($this->panel->logs);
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

    public function testCustomerActionsAnswerCustomerSafeText(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(['status' => 'suspended', 'suspensionReason' => 'overdue'])]);
        $answer = $this->module($api)->clientAction($this->params(), 'restart');
        $this->assertSame(ErrorCatalog::CUSTOMER_SUSPENDED, $answer);
        $this->assertStringNotContainsString('overdue', $answer);
    }

    public function testCustomerRebuildIsOffUnlessTheProductAllowsIt(): void
    {
        $this->linked();
        $api = new FakeGateway(['getService' => $this->service(), 'resetPasswordByEmail' => Fixtures::action('reset_password')]);
        $m = $this->module($api);
        $this->assertStringContainsString('not available', $m->clientAction($this->params(), 'resetPassword'));
        $this->assertSame([], $api->callsTo('resetPasswordByEmail'));
        $this->assertSame('success', $m->clientAction($this->params(['configoption7' => 'on']), 'resetPassword'));
        $this->assertCount(1, $api->callsTo('resetPasswordByEmail'));
    }

    public function testAdminReinstallKeepsTheCurrentImage(): void
    {
        $this->linked();
        $api = new FakeGateway([
            'getService' => $this->service(),
            'listImages' => [['id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04']],
            'reinstall' => Fixtures::action('reinstall'),
        ]);
        $this->assertSame('success', $this->module($api)->adminAction($this->params(), 'reinstall'));
        $this->assertSame(['imageId' => 'ubuntu-24.04', 'hostname' => 'node1.acme.example'], $api->callsTo('reinstall')[0]['args'][1]);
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
        $this->assertFalse($cx['canRebuild']);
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
