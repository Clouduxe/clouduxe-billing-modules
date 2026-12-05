<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\IdempotencyKey;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\UsageView;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    public function testKeyIsDerivedFromPanelServiceAndAction(): void
    {
        $ref = Fixtures::ref();
        $this->assertSame('cxm1.whmcs.a1b2c3d4.18342.create.g0', IdempotencyKey::derive($ref, 'create', 0));
        $this->assertSame(IdempotencyKey::derive($ref, 'create', 0), IdempotencyKey::derive(Fixtures::ref(), 'create', 0));
        $this->assertNotSame(IdempotencyKey::derive($ref, 'create', 0), IdempotencyKey::derive($ref, 'create', 1));
        $this->assertNotSame(IdempotencyKey::derive($ref, 'suspend-mark', 0), IdempotencyKey::derive($ref, 'unsuspend-mark', 0));
        $this->assertNotSame(IdempotencyKey::derive($ref, 'create', 0), IdempotencyKey::derive(Fixtures::ref(18342, 'otherinstall'), 'create', 0));
    }

    public function testKeyCleansTheActionAndStaysWithinTheApiRule(): void
    {
        $ref = new PanelRef('whmcs', str_repeat('i', 32), str_repeat('9', 40));
        $key = IdempotencyKey::derive($ref, 'plan-' . str_repeat('vps nvme/8 mumbai ', 6), 12);
        $this->assertLessThanOrEqual(128, strlen($key));
        $this->assertTrue(IdempotencyKey::isValid($key));
        $other = IdempotencyKey::derive($ref, 'plan-' . str_repeat('vps nvme/8 mumbai ', 6), 13);
        $this->assertNotSame($key, $other, 'two long keys must not collide');
        $this->assertSame('plan-vps-nvme-8', IdempotencyKey::clean('plan-vps nvme/8'));
    }

    public function testPanelRefReferenceAndMetadata(): void
    {
        $ref = Fixtures::ref();
        $this->assertSame('whmcs:a1b2c3d4:18342', $ref->reference());
        $this->assertSame(['panel' => 'whmcs', 'panelInstall' => 'a1b2c3d4', 'panelServiceId' => '18342', 'panelClientId' => '77'], $ref->metadata());
        $this->assertTrue($ref->matches(['panel' => 'whmcs', 'panelInstall' => 'a1b2c3d4', 'panelServiceId' => '18342']));
        $this->assertFalse($ref->matches(['panel' => 'whmcs', 'panelInstall' => 'zzz', 'panelServiceId' => '18342']));
        $this->expectException(\InvalidArgumentException::class);
        new PanelRef('whmcs', 'bad id!', 1);
    }

    public function testLinkStateRoundTripsAndAdvances(): void
    {
        $s = new LinkState('o', 's', 'a', true, ['create' => 2]);
        $s->advance('create');
        $s->advance('power-boot');
        $back = LinkState::fromArray($s->toArray());
        $this->assertSame(3, $back->generation('create'));
        $this->assertSame(1, $back->generation('power-boot'));
        $this->assertSame(0, $back->generation('terminate'));
        $this->assertTrue($back->panelSuspended);
        $back->unlink();
        $this->assertFalse($back->isLinked());
        $this->assertSame(3, $back->generation('create'), 'unlink keeps the counters so no key is reused');
        $this->assertFalse(LinkState::fromArray(['serviceId' => ''])->isLinked());
    }

    public function testHostnameRules(): void
    {
        $this->assertTrue(Hostname::isValid('node1.acme.example'));
        $this->assertFalse(Hostname::isValid('node1'));
        $this->assertFalse(Hostname::isValid('1.2.3.4'));
        $this->assertFalse(Hostname::isValid('-bad.example.com'));
        $this->assertFalse(Hostname::isValid('a.example.com.'));
        $this->assertSame('shop.example.com', Hostname::choose('Shop.Example.com.', '42', 'servers.example.net'));
        $this->assertSame('srv42.servers.example.net', Hostname::choose('', '42', 'servers.example.net'));
        $this->assertSame('srv42.servers.example.net', Hostname::choose('localhost', '42', 'servers.example.net'));
        $this->expectException(ModuleException::class);
        Hostname::choose('node1', '42', null);
    }

    public function testBillingCycles(): void
    {
        $this->assertSame(1, BillingCycle::resolve('match', 'Monthly'));
        $this->assertSame(6, BillingCycle::resolve('', 'Semi-Annually'));
        $this->assertSame(36, BillingCycle::resolve('match', 'Triennially'));
        $this->assertSame(12, BillingCycle::resolve('12', 'Monthly'));
        $this->assertSame(24, BillingCycle::resolve('match', null, BillingCycle::fromUnit(2, 'year')));
        $this->expectException(ModuleException::class);
        BillingCycle::resolve('match', 'One Time');
    }

    public function testCyclesFromCountAndUnit(): void
    {
        $this->assertSame(1, BillingCycle::fromUnit(1, 'month'));
        $this->assertSame(3, BillingCycle::fromUnit('3', 'Months'));
        $this->assertSame(12, BillingCycle::fromUnit(1, 'year'));
        $this->assertSame(36, BillingCycle::fromUnit(3, 'years'));
        $this->assertSame(6, BillingCycle::fromUnit(6, 'month'));
        $this->assertNull(BillingCycle::fromUnit(2, 'month'), 'Clouduxe has no 2-month cycle');
        $this->assertNull(BillingCycle::fromUnit(1, 'week'));
        $this->assertNull(BillingCycle::fromUnit(30, 'day'));
        $this->assertNull(BillingCycle::fromUnit(1, 'onetime'));
        $this->assertNull(BillingCycle::fromUnit(0, 'month'));
        $this->assertNull(BillingCycle::fromUnit(null, 'month'));
    }

    public function testOrderItemCarriesReferenceAndMetadata(): void
    {
        $ref = Fixtures::ref();
        $item = (new OrderSpec('vps-nvme-4-mumbai', 1, 'Node1.Acme.Example', 'ubuntu-24.04', 'Customer 77', ['backups' => 'daily']))->toOrderItem($ref);
        $this->assertSame([
            'planId' => 'vps-nvme-4-mumbai',
            'billingCycleMonths' => 1,
            'hostname' => 'node1.acme.example',
            'imageId' => 'ubuntu-24.04',
            'options' => ['backups' => 'daily'],
            'label' => 'Customer 77',
            'reference' => 'whmcs:a1b2c3d4:18342',
            'metadata' => $ref->metadata(),
        ], $item);
    }

    public function testOrderItemRefusesBadInput(): void
    {
        foreach ([new OrderSpec('', 1), new OrderSpec('vps-nvme-4-mumbai', 2), new OrderSpec('vps-nvme-4-mumbai', 1, 'node1')] as $spec) {
            try {
                $spec->toOrderItem(Fixtures::ref());
                $this->fail('expected a refusal');
            } catch (ModuleException $e) {
                $this->assertSame(ModuleException::FINAL, $e->retry);
            }
        }
    }

    public function testProxyPorts(): void
    {
        $this->assertSame([
            ['protocol' => 'tcp', 'portStart' => 25565, 'portEnd' => 25565],
            ['protocol' => 'udp', 'portStart' => 27015, 'portEnd' => 27030],
        ], OrderSpec::parsePorts('tcp:25565, UDP:27015-27030'));
        $this->expectException(ModuleException::class);
        OrderSpec::parsePorts('tcp:70000');
    }

    public function testRedactorRemovesSecretsAndTokens(): void
    {
        $out = Redactor::scrub([
            'serviceid' => 5,
            'serverpassword' => 'cxk_live_abc123',
            'serveraccesshash' => 'x',
            'clientsdetails' => ['email' => 'a@b.example'],
            'note' => 'token cxk_test_Zz9 used',
            'nested' => ['api_token' => 'y', 'ok' => 'fine'],
        ]);
        $this->assertSame(5, $out['serviceid']);
        $this->assertSame(Redactor::MASK, $out['serverpassword']);
        $this->assertSame(Redactor::MASK, $out['serveraccesshash']);
        $this->assertSame(Redactor::MASK, $out['clientsdetails']);
        $this->assertSame('token cxk_[redacted] used', $out['note']);
        $this->assertSame(['api_token' => Redactor::MASK, 'ok' => 'fine'], $out['nested']);
        $this->assertStringNotContainsString('abc123', (string) json_encode($out));
    }

    public function testUsageUnits(): void
    {
        $u = UsageView::fromUsage(['inboundBytes' => 1048576, 'outboundBytes' => '3145728', 'allowanceBytes' => null, 'periodStart' => '2026-12-01', 'periodEnd' => '2026-12-31', 'updatedAt' => null]);
        $this->assertSame(4194304, $u->totalBytes());
        $this->assertSame(4, UsageView::toMegabytes($u->totalBytes()));
        $this->assertNull(UsageView::toMegabytes($u->allowanceBytes));
        $this->assertSame('4.0 MB', UsageView::human($u->totalBytes()));
    }
}
